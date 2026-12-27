<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_media\Kernel;

use Drupal\aincient_pages\SiteIdentity;
use Drupal\aincient_studio_media\Controller\MediaEditController;
use Drupal\Core\Database\Database;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Discarding a generated image unpublishes it, reversibly (DECISIONS 0512).
 *
 * B4: the Pages agent reused an image the owner had rejected, because every
 * generation is published at once and find_reference searched newest first
 * with no status filter. Discard unpublishes; find_reference skips unpublished
 * images; and an image still placed where visitors see it can't be discarded.
 */
#[RunTestsInSeparateProcesses]
final class MediaDiscardTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'key', 'file', 'image', 'media',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
    'aincient_chat', 'aincient_studio_media', 'language', 'content_translation',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('node');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->installConfig(['system', 'field', 'media', 'node']);

    MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'image',
      'source_configuration' => ['source_field' => 'field_media_image'],
    ])->save();
    FieldStorageConfig::create(['field_name' => 'field_media_image', 'entity_type' => 'media', 'type' => 'image'])->save();
    FieldConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'bundle' => 'image',
      'label' => 'Image',
      'settings' => ['alt_field' => TRUE, 'file_extensions' => 'png', 'uri_scheme' => 'public'],
    ])->save();
    ImageStyle::create(['name' => 'media_library', 'label' => 'Media Library'])->save();

    // aincient_pages may already provide the page type and its fields.
    if (NodeType::load('aincient_page') === NULL) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    }
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      if (FieldStorageConfig::loadByName('node', $name) === NULL) {
        FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string_long'])->save();
      }
      if (FieldConfig::loadByName('node', 'aincient_page', $name) === NULL) {
        FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name])->save();
      }
    }

    // uid 1 is the superuser; the person under test is an ordinary editor.
    $this->createUser([], NULL, FALSE, ['uid' => 1]);
    $this->setUpCurrentUser([], [
      'access content',
      'administer media',
      'view any unpublished content',
      'administer aincient pages',
      'use aincient studio media',
    ]);
  }

  private function makeImage(string $name): MediaInterface {
    $path = 'public://' . $name . '.png';
    file_put_contents($path, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    ));
    $file = File::create(['uri' => $path, 'status' => 1]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $name],
    ]);
    $media->save();
    return $media;
  }

  private function controller(): MediaEditController {
    return MediaEditController::create($this->container);
  }

  private function reload(MediaInterface $media): MediaInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache([$media->id()]);
    return $storage->load($media->id());
  }

  private function findReference(string $query): string {
    $tool = $this->container->get('plugin.manager.aincient.capabilities')->createInstance('aincient_pages:find_reference');
    $tool->setContextValue('types', 'media');
    $tool->setContextValue('query', $query);
    $tool->execute();
    return $tool->getReadableOutput();
  }

  /**
   * Who works in the Media studio names and describes images; the picture
   * itself, its focus point and its place in the Library take the right to
   * change the image.
   */
  public function testAnEditorChangesTheWordsOnly(): void {
    $image = $this->makeImage('harbour');
    $this->setUpCurrentUser([], ['access content', 'view media', 'use aincient studio media']);
    $save = fn(array $body) => $this->controller()->save($this->reload($image), Request::create('/', 'POST', content: json_encode($body)));

    $response = $save(['name' => 'Harbour at dawn', 'alt' => 'Boats in the harbour at dawn']);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $item = json_decode((string) $response->getContent(), TRUE)['item'];
    $this->assertSame(['Harbour at dawn', 'Boats in the harbour at dawn'], [$item['name'], $item['alt']]);
    $this->assertSame([FALSE, FALSE], [$item['may_change'], $item['may_delete']]);

    // Together with something else, nothing is written.
    $this->assertSame(403, $save(['name' => 'Moved', 'focal' => ['x' => 1, 'y' => 1]])->getStatusCode());
    $this->assertSame('Harbour at dawn', $this->reload($image)->label());
    $this->assertSame(403, $this->controller()->replaceFile($image, Request::create('/', 'POST'))->getStatusCode());
    $this->assertSame(403, $this->controller()->replaceFrom($image, Request::create('/', 'POST'))->getStatusCode());
    $this->assertSame(403, $this->controller()->discard($image)->getStatusCode());
    $this->assertSame(403, $this->controller()->delete($image)->getStatusCode());

    // An image they may not see is not theirs to describe.
    $image = $this->reload($image);
    $image->setUnpublished()->save();
    // Access is remembered for one request; the next one starts afresh.
    \Drupal::entityTypeManager()->getAccessControlHandler('media')->resetCache();
    $this->assertSame(403, $save(['alt' => 'Hidden'])->getStatusCode());
  }

  /**
   * Who may change an image is told so with it.
   */
  public function testTheImageSaysWhatMayBeDone(): void {
    $detail = json_decode((string) $this->controller()->detail($this->makeImage('pier'))->getContent(), TRUE);
    $this->assertSame([TRUE, TRUE], [$detail['may_change'], $detail['may_delete']]);
  }

  /**
   * Discard unpublishes, Restore publishes again; both report the new status.
   */
  public function testDiscardAndRestore(): void {
    $media = $this->makeImage('Rejected hero');

    $response = $this->controller()->discard($media);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('unpublished', json_decode((string) $response->getContent(), TRUE)['item']['status']);
    $this->assertFalse($this->reload($media)->isPublished());

    $response = $this->controller()->restore($this->reload($media));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($this->reload($media)->isPublished());
  }

  /**
   * The Pages agent never offers a discarded image (B4).
   */
  public function testFindReferenceSkipsDiscardedImages(): void {
    $kept = $this->makeImage('Hero kept');
    $rejected = $this->makeImage('Hero rejected');

    $before = $this->findReference('Hero');
    $this->assertStringContainsString('media:' . $rejected->id(), $before);

    $this->controller()->discard($rejected);
    $after = $this->findReference('Hero');
    $this->assertStringContainsString('media:' . $kept->id(), $after);
    $this->assertStringNotContainsString('media:' . $rejected->id(), $after);

    // All matches discarded → the usual "nothing found" answer, no tokens.
    $this->controller()->discard($this->reload($kept));
    $this->assertStringContainsString('No content', $this->findReference('Hero'));
  }

  /**
   * An image still placed on a page can't be discarded; an unplaced one can.
   */
  public function testDiscardRefusedWhileUsedOnAPage(): void {
    $used = $this->makeImage('Used');
    $other = $this->makeImage('Other');
    Node::create([
      'type' => 'aincient_page',
      'title' => 'Home',
      'field_page_content' => json_encode(['hero' => ['image' => 'media:' . $used->id()]]),
    ])->save();

    $response = $this->controller()->discard($used);
    $this->assertSame(409, $response->getStatusCode());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(['Page: Home'], $body['placements']);
    $this->assertTrue($this->reload($used)->isPublished());

    $this->assertSame(200, $this->controller()->discard($other)->getStatusCode());
  }

  /**
   * The site logo counts as a placement too.
   */
  public function testDiscardRefusedWhileItIsTheLogo(): void {
    $logo = $this->makeImage('Logo');
    $this->config(SiteIdentity::CONFIG)->set('logo', 'media:' . $logo->id())->save();

    $response = $this->controller()->discard($logo);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertContains('Site identity', json_decode((string) $response->getContent(), TRUE)['placements']);
  }

  /**
   * Deleting is refused like discarding, and names the places.
   */
  public function testDeleteRefusedWhileInUse(): void {
    $used = $this->makeImage('Used');
    $other = $this->makeImage('Other');
    $this->page('Home', $used);

    $response = $this->controller()->delete($used);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertSame(['Page: Home'], json_decode((string) $response->getContent(), TRUE)['placements']);
    $this->assertNotNull($this->reload($used));

    $this->assertSame(200, $this->controller()->delete($other)->getStatusCode());
  }

  /**
   * The live page counts, also when a newer draft no longer has the image.
   */
  public function testTheLivePageCountsUnderANewerDraft(): void {
    $image = $this->makeImage('Only live');
    $page = $this->page('Home', $image);
    $page->setNewRevision();
    $page->isDefaultRevision(FALSE);
    $page->set('field_page_content', '{}')->save();

    $this->assertSame(409, $this->controller()->discard($image)->getStatusCode());
    $this->assertSame(409, $this->controller()->delete($image)->getStatusCode());

    // Published without the image: only the history still has it.
    $page->setNewRevision();
    $page->isDefaultRevision(TRUE);
    $page->save();
    $this->assertSame(200, $this->controller()->delete($image)->getStatusCode());
  }

  /**
   * A draft in one language counts when another language has a newer one.
   */
  public function testADraftInEachLanguageCounts(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $image = $this->makeImage('German draft');
    $page = $this->page('Home', NULL);
    $page->addTranslation('de', ['title' => 'Start', 'field_page_content' => '{}'])->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    $german = $storage->createRevision($storage->load($page->id())->getTranslation('de'), FALSE);
    $german->set('field_page_content', $this->content($image))->save();
    $english = $storage->createRevision($storage->load($page->id()), FALSE);
    $english->set('title', 'Home again')->save();

    $response = $this->controller()->delete($image);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertSame(['Page: Home (German)'], json_decode((string) $response->getContent(), TRUE)['placements']);

    // By the title it has now, not the one the German version remembers.
    $live = $storage->createRevision($storage->load($page->id()));
    $live->set('title', 'Welcome')->save();
    $usage = $this->container->get('aincient_pages.media_usage');
    $this->assertSame(['Page: Welcome (German)'], $usage->placements($image->id()));

    // Live in German only: the language is named as well.
    $german = $storage->createRevision($storage->loadRevision($german->getRevisionId())->getTranslation('de'));
    $german->save();
    $this->assertSame(['Page: Welcome (German)'], $usage->placements($image->id()));
  }

  /**
   * The old copy of another language inside a language's version is history,
   * and so is a translation that was deleted.
   */
  public function testOldCopiesInAnotherLanguagesVersionDoNotCount(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $english = $this->makeImage('English');
    $page = $this->page('Home', $english);
    $german = $storage->createRevision($storage->load($page->id())->addTranslation('de', ['title' => 'Start', 'field_page_content' => '{}']));
    $german->save();
    $this->assertSame(409, $this->controller()->discard($english)->getStatusCode());
    $live = $storage->createRevision($storage->load($page->id()));
    $live->set('field_page_content', '{}')->save();
    $this->assertSame(200, $this->controller()->discard($english)->getStatusCode());

    $image = $this->makeImage('German');
    $german = $storage->createRevision($storage->load($page->id())->getTranslation('de'));
    $german->set('field_page_content', $this->content($image))->save();
    $this->assertSame(409, $this->controller()->discard($image)->getStatusCode());
    $page = $storage->load($page->id());
    $page->removeTranslation('de');
    $page->setNewRevision();
    $page->save();
    $this->assertSame(200, $this->controller()->discard($image)->getStatusCode());
  }

  /**
   * The search reads each field by itself: joined, every language of a version
   * multiplies the rows of every other field.
   */
  public function testTheSearchDoesNotJoinTheFields(): void {
    $image = $this->makeImage('Used');
    $this->page('Home', $image);
    Database::startLog('usage');
    $this->assertSame(['Page: Home'], $this->container->get('aincient_pages.media_usage')->placements($image->id()));
    $searches = array_filter(array_column(Database::getLog('usage'), 'query'), static fn(string $query): bool => str_contains($query, 'node_revision__field'));
    $searches = array_filter($searches, static fn(string $query): bool => stripos($query, 'LIKE') !== FALSE);
    $this->assertNotEmpty($searches);
    foreach ($searches as $query) {
      $this->assertSame(1, substr_count($query, 'JOIN'), $query);
    }
  }

  /**
   * The image a page shows when it is shared counts.
   */
  public function testTheSharingImageCounts(): void {
    if (FieldConfig::loadByName('node', 'aincient_page', 'field_metatag') === NULL) {
      FieldStorageConfig::create(['field_name' => 'field_metatag', 'entity_type' => 'node', 'type' => 'string_long'])->save();
      FieldConfig::create(['field_name' => 'field_metatag', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Meta'])->save();
    }
    $image = $this->makeImage('Card');
    $page = $this->page('Home', NULL);
    $page->set('field_metatag', json_encode(['og_image' => 'media:' . $image->id()]))->save();

    $this->assertSame(409, $this->controller()->delete($image)->getStatusCode());
  }

  /**
   * What the console asks before it offers to delete.
   */
  public function testUsageAnswersBeforeDeleting(): void {
    $used = $this->makeImage('Used');
    $this->page('Home', $used);
    $answer = fn(MediaInterface $media): array => json_decode((string) $this->controller()->usage($media)->getContent(), TRUE);
    $this->assertSame(['placements' => ['Page: Home'], 'locked_drafts' => []], $answer($used));
    $this->assertSame(['placements' => [], 'locked_drafts' => []], $answer($this->makeImage('Other')));

    $this->setUpCurrentUser([], ['access content', 'use aincient studio media']);
    $this->assertSame(403, $this->controller()->usage($used)->getStatusCode());
  }

  private function content(MediaInterface $image): string {
    return (string) json_encode(['hero' => ['image' => 'media:' . $image->id()]]);
  }

  private function page(string $title, ?MediaInterface $image): Node {
    $page = Node::create(['type' => 'aincient_page', 'title' => $title, 'field_page_content' => $image ? $this->content($image) : '{}']);
    $page->save();
    return $page;
  }

}
