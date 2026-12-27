<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_assistant_ui\Form\SettingsForm as AssistantForm;
use Drupal\aincient_chat\Form\SettingsForm as ChatForm;
use Drupal\aincient_core\Form\PricingForm;
use Drupal\aincient_core\Form\SharedDraftsForm;
use Drupal\aincient_mail\Form\MailSettingsForm;
use Drupal\aincient_pages\Form\BrandForm;
use Drupal\aincient_pages\Form\BrandRestoreForm;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Yaml\Yaml;

/**
 * The settings forms outside the console: saved as they are, they change
 * nothing; with one field changed, only that.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SettingsFormsTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'filter', 'key', 'file', 'workflows', 'content_moderation',
    'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_node_processor',
    'flowdrop_workflow',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat', 'aincient_mail', 'aincient_assistant_ui',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('aincient_brand_revision');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_core', 'aincient_pages', 'aincient_mail', 'aincient_assistant_ui']);
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
  }

  /**
   * Every value of a form as it stands, then the changes, and Save.
   */
  private function save(string $class, array $changes = [], array $args = []): void {
    $builder = $this->container->get('form_builder');
    $state = (new FormState())->addBuildInfo('args', $args);
    $form = $builder->buildForm($class, $state);
    $values = [];
    $walk = function (array $element) use (&$walk, &$values, $changes): void {
      foreach (Element::children($element) as $key) {
        $child = $element[$key];
        if (in_array($child['#type'] ?? '', ['managed_file', 'checkboxes', 'file'], TRUE)) {
          $this->assertTrue(NestedArray::keyExists($changes, $child['#parents']), implode('.', $child['#parents']) . ' is not filled in by this test: say what it holds.');
          continue;
        }
        if (!empty($child['#input']) && array_key_exists('#value', $child) && !in_array($child['#type'], ['submit', 'button', 'token'], TRUE) && !in_array($key, ['form_build_id', 'form_id'], TRUE)) {
          if ($child['#type'] !== 'checkbox' || !empty($child['#checked'])) {
            NestedArray::setValue($values, $child['#parents'], $child['#value']);
          }
        }
        $walk($child);
      }
    };
    $walk($form);
    $values = array_replace_recursive($values, $changes);
    $state = (new FormState())->addBuildInfo('args', $args)->setValues($values);
    $builder->submitForm($class, $state);
    $this->assertSame([], $state->getErrors());
    $this->container->get('config.factory')->reset();
  }

  #[DataProvider('forms')]
  public function testSavedAsItIsNothingChanges(string $class, array $before, array $change, string $config, string $key, mixed $value): void {
    foreach ($before as $name => $data) {
      $edit = $this->config($name);
      foreach ($data as $at => $to) {
        $edit->set($at, $to);
      }
      $edit->save();
    }
    $names = array_unique([$config, ...array_keys($before)]);
    $read = fn(): array => array_map(fn(string $name): array => $this->config($name)->getRawData(), array_combine($names, $names));
    $this->save($class);
    $was = $read();
    foreach ($before as $name => $data) {
      foreach ($data as $at => $to) {
        $this->assertEquals($to, $this->config($name)->get($at), "$name:$at is kept.");
      }
    }
    $this->save($class);
    $this->assertEquals($was, $read(), 'A second save changes nothing either.');

    $this->save($class, $change);
    $this->assertEquals($value, $this->config($config)->get($key));
    NestedArray::setValue($was[$config], explode('.', $key), $value);
    $this->assertEquals($was, $read(), 'Only that changed.');
  }

  public static function forms(): array {
    return [
      'mail' => [
        MailSettingsForm::class,
        ['aincient_mail.settings' => ['transport_type' => 'smtp', 'host' => 'mail.test', 'port' => 465, 'username' => 'me', 'encryption' => 'ssl', 'api_key' => 'mail_default_key']],
        ['host' => 'other.test'], 'aincient_mail.settings', 'host', 'other.test',
      ],
      'shared drafts' => [
        SharedDraftsForm::class,
        ['aincient_core.shared_drafts' => ['cleanup' => ['delete_locked' => TRUE, 'retention_days' => 40, 'keep_latest_locked' => TRUE, 'keep_idle_active' => FALSE, 'idle_days' => 50]]],
        ['cleanup' => ['retention_days' => 41]], 'aincient_core.shared_drafts', 'cleanup.retention_days', 41,
      ],
      'shared drafts that are never deleted' => [
        SharedDraftsForm::class,
        ['aincient_core.shared_drafts' => ['cleanup' => ['delete_locked' => FALSE, 'retention_days' => 200, 'keep_latest_locked' => TRUE, 'keep_idle_active' => TRUE, 'idle_days' => 50]]],
        ['cleanup' => ['idle_days' => 51]], 'aincient_core.shared_drafts', 'cleanup.idle_days', 51,
      ],
      'look of the assistant' => [
        AssistantForm::class, ['aincient_assistant_ui.settings' => ['theme' => 'dark', 'allow_user_switch' => FALSE]], ['theme' => 'light'], 'aincient_assistant_ui.settings', 'theme', 'light',
      ],
      'brand' => [
        BrandForm::class,
        [
          'aincient_pages.brand' => ['tokens' => ['brand_primary' => '#112233']],
          'aincient_pages.identity' => ['guidelines' => ['name' => 'Kiosk', 'tagline' => 'Open late', 'description' => 'A shop', 'tone' => 'Plain', 'imagery_style' => 'Warm light', 'imagery_avoid' => 'Stock photos'], 'footer_note' => 'Note', 'logo' => 'media:12'],
        ],
        ['guidelines' => ['tagline' => 'Open early']], 'aincient_pages.identity', 'guidelines.tagline', 'Open early',
      ],
    ];
  }

  /**
   * A password that is not typed again is kept.
   */
  public function testTheMailPasswordIsKept(): void {
    $keys = $this->container->get('aincient_mail.key_store');
    $this->save(MailSettingsForm::class, ['smtp_password' => 'geheim']);
    $this->assertTrue($keys->hasSmtpPassword());
    $this->save(MailSettingsForm::class);
    $this->assertTrue($keys->hasSmtpPassword());
    $this->assertStringNotContainsString('geheim', json_encode($this->config('aincient_mail.settings')->getRawData()));
  }

  /**
   * The agents and welcome words of a studio stay when the form is saved.
   */
  public function testTheStudiosKeepTheirAgents(): void {
    $shipped = Yaml::parseFile(dirname(__DIR__, 7) . '/config/sync/aincient_chat.settings.yml');
    $words = $shipped['workflow_metadata'];
    foreach (array_keys($words) as $id) {
      FlowDropWorkflow::create(['id' => $id, 'label' => $id, 'nodes' => [], 'edges' => []])->save();
    }
    // One of a pack that is away, and an agent that is.
    $studios = ['general' => ['agents' => ['aincient_operator_agent_loop', 'away'], 'default' => 'away'], 'gone' => ['agents' => ['of_a_pack'], 'default' => 'of_a_pack']];
    $words['of_a_pack'] = ['welcome' => 'Hello'];
    $this->config('aincient_chat.settings')->set('default_studio', 'general')->set('studios', $studios)->set('workflow_metadata', $words)->save();
    $agents = [];
    foreach ($this->container->get('plugin.manager.aincient.studios')->keys() as $key) {
      $agents[$key]['agents'] = $key === 'general' ? ['aincient_operator_agent_loop' => 'aincient_operator_agent_loop', 'away' => 'away'] : [];
    }
    $this->save(ChatForm::class, ['studios' => $agents]);
    $kept = fn(): array => [$this->config('aincient_chat.settings')->get('studios'), $this->config('aincient_chat.settings')->get('workflow_metadata')];
    $this->assertEquals([$studios, $words], $kept());

    // Taken over by a studio that is there: an agent belongs to one.
    FlowDropWorkflow::create(['id' => 'of_a_pack', 'label' => 'Pack', 'nodes' => [], 'edges' => []])->save();
    $agents['general']['agents']['of_a_pack'] = 'of_a_pack';
    $this->save(ChatForm::class, ['studios' => $agents]);
    $this->assertSame(['aincient_operator_agent_loop', 'of_a_pack', 'away'], array_values(array_unique([...array_diff($kept()[0]['general']['agents'], ['away']), 'away'])));
    $this->assertArrayNotHasKey('gone', $kept()[0]);

    // Without any workflow there is nothing to save.
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->delete($storage->loadMultiple());
    $form = $this->container->get('form_builder')->getForm(ChatForm::class);
    $this->assertArrayNotHasKey('actions', $form);
  }

  /**
   * What somebody types as a price is what counts afterwards, for a model that
   * is used and for one that no role uses.
   */
  #[TestWith([TRUE])]
  #[TestWith([FALSE])]
  public function testThePricesThatAreTyped(bool $used): void {
    if ($used) {
      $this->container->get('aincient_core.model_role_resolver')->bind('task', 'anthropic', 'claude-own');
    }
    // One known to end, one that differs from the first by a sign only.
    $rates = ['provider' => 'anthropic', 'model' => 'claude-own', 'input_per_mtok' => 1.5, 'output_per_mtok' => 7.25, 'source' => 'The price list', 'checked' => '2026-01-01', 'expires' => '2026-02-01', 'note' => 'As agreed'];
    $other = ['model' => 'claude.own', 'input_per_mtok' => 3.0] + $rates;
    $this->config('aincient_core.pricing')->set('models', [$rates, $other])->save();
    $stored = fn(): array => $this->config('aincient_core.pricing')->get('models');
    $this->save(PricingForm::class);
    $this->assertEquals([$rates, $other], $stored(), 'Nothing was touched: also not when it was checked, and when it ends.');

    $key = 'anthropic__claude-own';
    // Looked up and still right: the day counts, and an end that has passed goes.
    $this->save(PricingForm::class, ['models' => [$key => ['confirmed' => 1]]]);
    [$now, $second] = $stored();
    $this->assertEquals([['checked' => date('Y-m-d')] + array_diff_key($rates, ['expires' => 1]), $other], [$now, $second]);
    $this->save(PricingForm::class, ['models' => [$key => ['rates' => ['output' => '8.5']]]]);
    [$now, $second] = $stored();
    $this->assertEquals($other, $second);
    $this->assertSame([1.5, 8.5, 'As agreed'], [$now['input_per_mtok'], $now['output_per_mtok'], $now['note']]);
    $this->assertNotSame('The price list', $now['source']);
    $this->assertArrayNotHasKey('expires', $now, 'The end was that of the old price.');

    $this->save(PricingForm::class, ['models' => [$key => ['choice' => 'free']]]);
    $this->assertTrue($stored()[0]['free']);
    $this->assertArrayNotHasKey('input_per_mtok', $stored()[0]);
    $this->save(PricingForm::class, ['models' => [$key => ['choice' => 'none']]]);
    $this->assertEquals([$other], $stored());
  }

  /**
   * An earlier brand is put back by the form that asks first.
   */
  public function testAnEarlierBrandIsPutBack(): void {
    $brand = $this->container->get('aincient_pages.brand');
    $brand->update(['brand_primary' => '#111111']);
    $first = (int) $this->container->get('aincient_pages.brand_revisioner')->recent()[0]->id();
    $brand->update(['brand_primary' => '#222222']);
    $this->save(BrandRestoreForm::class, ['confirm' => 1], [$first]);
    $this->assertSame('#111111', $brand->tokens()['brand_primary']);
  }

  /**
   * The brand form holds the whole brand as it was when it was opened: saving
   * it after somebody else published would put all of that back live.
   */
  #[TestWith(['aincient_pages.brand', 'tokens', ['brand_primary' => '#445566']])]
  #[TestWith(['aincient_pages.identity', 'guidelines.name', 'Borealis'])]
  public function testAnOldBrandFormDoesNotUndoAPublish(string $config, string $key, mixed $published): void {
    $builder = $this->container->get('form_builder');
    $state = new FormState();
    $form = $builder->buildForm(BrandForm::class, $state);
    $this->config($config)->set($key, $published)->save();

    $state = (new FormState())->setValues([
      'aincient_opened' => $form['aincient_opened']['#value'] ?? '',
      'guidelines' => ['name' => 'Kiosk'],
    ]);
    $builder->submitForm(BrandForm::class, $state);
    $this->assertStringContainsString('Load the page again', implode(' ', array_map('strval', $state->getErrors())));
    $this->container->get('config.factory')->reset();
    $this->assertEquals($published, $this->config($config)->get($key));
  }

}
