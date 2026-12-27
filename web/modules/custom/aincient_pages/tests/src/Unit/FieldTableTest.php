<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\FieldTable;
use Drupal\aincient_pages\MarkdownRenderer;
use Drupal\aincient_pages\Twig\InlineMarkdownExtension;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Every built-in form field has a label and a control that fits its text.
 */
#[Group('aincient_pages')]
final class FieldTableTest extends UnitTestCase {

  /**
   * What a one-line box shows before it cuts the text.
   */
  private const LINE_LENGTH = 45;

  /**
   * One line on purpose, though a long one is cut: a heading takes no breaks.
   */
  private const LONG_LINES = ['heading'];

  /**
   * [component, rows prop or NULL, field, template source, example values].
   */
  private static function fields(): array {
    $dir = dirname(__DIR__, 4) . '/atelier/components';
    $out = [];
    foreach (glob("$dir/*/*.component.yml") as $file) {
      $atelier = Yaml::parseFile($file)['thirdPartySettings']['atelier'] ?? [];
      if (!in_array($atelier['tier'] ?? '', ['section', 'layout', 'reference'], TRUE)) {
        continue;
      }
      $name = basename(dirname($file));
      // The grid prints its rows through the card.
      $twig = file_get_contents(dirname($file) . "/$name.twig") . ($name === 'grid' ? file_get_contents("$dir/card/card.twig") : '');
      $examples = array_column($atelier['examples'] ?? [], 'props');
      foreach ($atelier['props'] ?? [] as $prop => $hint) {
        $out[] = [$name, NULL, $prop, $twig, array_column($examples, $prop)];
        if (preg_match('/^\[\{([^}\[]*)\}\]$/', (string) $hint, $m)) {
          $rows = array_merge([], ...array_column($examples, $prop));
          foreach (array_merge(explode(',', $m[1]), $atelier['rows'][$prop]['studio_fields'] ?? []) as $field) {
            $out[] = [$name, $prop, trim($field), $twig, array_column($rows, trim($field))];
          }
        }
      }
    }
    return $out;
  }

  /**
   * No built-in field falls back to its prop name.
   */
  public function testEveryFieldIsInTheTable(): void {
    $fields = self::fields();
    $this->assertGreaterThan(100, count($fields));
    foreach ($fields as [$component, $rows, $field]) {
      $this->assertTrue(
        isset(FieldTable::FIELDS[$field]) || isset(FieldTable::FIELDS["$rows.$field"]),
        "$component: \"$field\" has no entry in FieldTable::FIELDS.",
      );
    }
    foreach (ComponentCatalog::UNIVERSAL_PROPS as $prop) {
      $this->assertArrayHasKey($prop, FieldTable::FIELDS);
    }
  }

  /**
   * A text our own examples can't fit on one line gets a box that grows.
   */
  public function testLongTextGetsMoreThanOneLine(): void {
    foreach (self::fields() as [$component, $rows, $field, , $values]) {
      if (in_array($field, self::LONG_LINES, TRUE) || ComponentCatalog::isLinkProp($field) || ComponentCatalog::isImageProp($field)) {
        continue;
      }
      if (!in_array(FieldTable::field($field, $rows)['control'], [FieldTable::LINE, FieldTable::RAW, FieldTable::ICON], TRUE)) {
        continue;
      }
      foreach (array_filter($values, 'is_string') as $value) {
        $this->assertLessThanOrEqual(self::LINE_LENGTH, mb_strlen($value), "$component: \"$field\" is one line, but an example is longer.");
      }
    }
  }

  /**
   * Enter in a growing box shows on the page: the template prints inline_md.
   */
  public function testMultilineFieldsShowTheirLineBreaks(): void {
    $checked = 0;
    foreach (self::fields() as [$component, $rows, $field, $twig]) {
      if (FieldTable::field($field, $rows)['control'] === FieldTable::MULTILINE) {
        $this->assertMatchesRegularExpression('/\b' . $field . '\|inline_md(\(true\))? \}\}/', $twig, "$component prints \"$field\" without its line breaks.");
        $checked++;
      }
    }
    $this->assertGreaterThanOrEqual(25, $checked);
    $filter = new InlineMarkdownExtension(new MarkdownRenderer());
    $this->assertSame("One<br>\nTwo", (string) $filter->render("One\nTwo"));
  }

  /**
   * A row field may differ from its word; an unknown word reads as its name.
   */
  public function testLookup(): void {
    $this->assertSame('Features', FieldTable::field('features')['label']);
    $this->assertSame("What's included", FieldTable::field('features', 'tiers')['label']);
    $this->assertSame(['label' => 'Show price', 'control' => 'line'], FieldTable::field('show_price'));
  }

}
