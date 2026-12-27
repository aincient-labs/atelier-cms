<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_drafts_test\NoteDraft;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\WorkingCopy\PageFormats;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The formats of a page's document (0649). `page-<n>.json` holds pages as that
 * format stored them, with every component and every field.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageFormatTest extends DraftEngineTestBase {

  protected static $modules = ['token', 'metatag'];

  private const FIXTURES = __DIR__ . '/../../fixtures/';

  private const DOCS = __DIR__ . '/../../../../../../../docs/';

  protected function setUp(): void {
    parent::setUp();
    $fields = ['field_teaser_title' => 'string', 'field_teaser_description' => 'string_long', 'field_teaser_image' => 'string', 'field_metatag' => 'metatag'];
    foreach ($fields as $name => $type) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'translatable' => TRUE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => TRUE])->save();
    }
  }

  /**
   * A renamed or dropped field without a step shows here: the text would be
   * under a name no component knows, so on no page.
   */
  public function testNoTextIsLost(): void {
    $formats = PageFormats::all();
    foreach ($formats->all as $format) {
      foreach ($this->stored($format->id) as $stored) {
        $page = $formats->upgrade($stored, $format->id);
        foreach ($page['sections'] ?? [] as $section) {
          $known = [...self::names($this->declared($section['component'])), 'anchor'];
          $this->assertSame([], array_values(array_diff(self::fields($section['props']), $known)), "$format->id, {$section['component']}: fields the component does not have. Renamed or removed? That is a new format with a step (PageFormats).");
        }
        $node = Node::create(['type' => 'aincient_page', 'title' => 'x', 'uid' => 1, 'moderation_state' => 'draft']);
        $this->pages()->writeSchema($node, $this->pages()->validate($page));
        $node->save();
        $saved = $this->pages()->loadLatest((string) $node->id())['schema'];
        $this->assertSame([], array_values(array_diff(self::texts($stored), self::texts($saved))), "$format->id, {$stored['type']}: text that is not on the saved page.");
      }
    }
  }

  /**
   * The pages of today's format have every component and every field, so that
   * the test above sees each of them.
   */
  public function testTheStoredPagesHaveEverything(): void {
    $format = PageFormats::all()->current();
    [$landing, $post] = $this->stored($format);
    $this->assertSame([], array_diff(PageContent::META_KEYS, array_keys($landing['meta'])));
    $this->assertSame([], array_diff(PageContent::TEASER_KEYS, array_keys($landing['teaser'])));
    $this->assertSame([], array_diff(PageContent::BLOG_CONTENT_KEYS, array_keys($post)));
    $sections = array_column($landing['sections'], 'props', 'component');
    $discovered = $this->container->get('aincient_pages.catalog')->discovered();
    foreach ($discovered->placeableNames() as $name) {
      if (($discovered->placeable($name)['provider'] ?? '') !== 'atelier') {
        continue;
      }
      $this->assertArrayHasKey($name, $sections, "Add a section with the component $name to the fixture of $format.");
      $this->assertSame([], array_values(array_diff(self::names($this->declared($name)), self::fields($sections[$name]))), "Add these fields of $name to the fixture of $format.");
    }
  }

  /**
   * @return list<array>
   *   A landing page and a blog post, as they were stored in $format.
   */
  private function stored(string $format): array {
    return json_decode(file_get_contents(self::FIXTURES . strtr($format, '/', '-') . '.json'), TRUE, 64, JSON_THROW_ON_ERROR);
  }

  /**
   * The editor has the format in its own code, so that a tab from before an
   * update cannot pass its changes off as new ones: both change together.
   */
  public function testTheEditorSpeaksTodaysFormat(): void {
    $chat = $this->container->get('extension.list.module')->getPath('aincient_chat');
    $this->assertStringContainsString('PAGE_FORMAT = "' . PageFormats::all()->current() . '"', file_get_contents($chat . '/chat-ui/src/page-ops.ts'));
  }

  /**
   * The list in the code is the docs page. To write it after a change:
   * `ddev exec WRITE_FORMATS=1 vendor/bin/phpunit --filter testTheDocsPage <this file>`.
   */
  public function testTheDocsPage(): void {
    if (!is_file(self::DOCS . 'shared-drafts.md')) {
      $this->markTestSkipped('The docs are not part of this copy.');
    }
    $page = "# Document formats\n\nMade from the lists in the code (`PageFormats` and its like) by `PageFormatTest`; do not edit. How they are used: `shared-drafts.md`.\n";
    foreach ($this->container->get('aincient_core.working_copy_kinds')->all() as $kind) {
      if ($kind->name === NoteDraft::KIND) {
        continue;
      }
      $page .= "\n## $kind->name\n";
      foreach (array_reverse($kind->content->formats()->all) as $format) {
        $page .= "\n**$format->id** · since Atelier $format->since\n\n$format->changed\n";
      }
    }
    if (getenv('WRITE_FORMATS')) {
      file_put_contents(self::DOCS . 'document-formats.md', $page);
    }
    $this->assertStringEqualsFile(self::DOCS . 'document-formats.md', $page, 'docs/document-formats.md is not what the code says: write it again (see this test).');
  }

  /**
   * What a component says its fields are.
   */
  private function declared(string $name): array {
    return $this->container->get('aincient_pages.catalog')->discovered()->placeable($name)['props'] ?? [];
  }

  /**
   * The names in it, those of its rows too: `features: '[{icon,title}]'`.
   *
   * @return list<string>
   */
  private static function names(array $declared): array {
    $names = [];
    foreach ($declared as $name => $shape) {
      $names[] = $name;
      if (is_string($shape) && str_starts_with($shape, '[')) {
        preg_match_all('/\w+/', $shape, $rows);
        array_push($names, ...array_map(static fn(string $row): string => "$name.$row", $rows[0]));
      }
    }
    return $names;
  }

  /**
   * The same names, of what is filled in.
   *
   * @return list<string>
   */
  private static function fields(array $props, string $in = ''): array {
    $fields = [];
    foreach ($props as $name => $value) {
      $fields[] = $in . $name;
      foreach (is_array($value) ? $value : [] as $row) {
        if (is_array($row)) {
          $names = array_keys($row);
          foreach ($row['blocks'] ?? [] as $block) {
            array_push($names, ...array_keys($block));
          }
          array_push($fields, ...array_map(static fn(string $n): string => "$in$name.$n", $names));
        }
      }
    }
    return array_values(array_unique($fields));
  }

  /**
   * Every text in it, wherever it is.
   *
   * @return list<string>
   */
  private static function texts(array $page): array {
    $texts = [];
    array_walk_recursive($page, static function (mixed $value) use (&$texts): void {
      if (is_string($value) && preg_match('/^[A-Z4]\w* ?/', $value)) {
        $texts[] = $value;
      }
    });
    return $texts;
  }

}
