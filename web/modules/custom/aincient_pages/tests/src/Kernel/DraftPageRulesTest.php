<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\WorkingCopy\PageDraftContent;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\revision_graph\RevisionGraph\BranchField;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared drafts against what the page itself says: a translation that follows
 * its source's layout, a page that moved on, a delete, an image in use.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftPageRulesTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
    FieldStorageConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Layout', 'translatable' => TRUE])->save();
    $this->config('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
  }

  private function drafts(): DraftStore {
    return $this->container->get('aincient_core.drafts.store');
  }

  /**
   * The sentences a batch was rejected with, by change.
   */
  private static function reasons(array $row): array {
    return array_map(static fn(array $refusal): string => $refusal['reason'], json_decode((string) $row['reason'], TRUE));
  }

  /**
   * A page with a German translation, published when $live.
   */
  private function translated(bool $live = FALSE): string {
    $id = (string) $this->page()->id();
    if ($live) {
      $this->assertNotNull($this->pages()->publish($id));
    }
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['title'] = 'Über uns';
    $this->assertNotNull($live ? $this->pages()->publish($id, $schema, 'de') : $this->pages()->saveDraft($schema, $id, 'de'));
    return $id;
  }

  /**
   * Edits of $changes on $target: stored, processed, answered.
   */
  private function edit($account, WorkingCopyTarget $target, string $channel, int $seq, array $opened, array $changes): array {
    $intake = $this->send($account, $target, ['channel' => $channel, 'seq' => $seq, 'draft' => $opened['draft'], 'base_version' => $opened['version'], 'changes' => $changes]);
    $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    return $this->row($intake->op);
  }

  /**
   * S1: a section list that comes from the source language is not changed in
   * the translation; its text is.
   */
  public function testATranslationThatFollowsTheLayoutTakesNoSectionChange(): void {
    $id = $this->translated();
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $hero = self::sectionId($opened['document'], 0);
    $seq = 0;
    foreach ([
      ['op' => 'add_section', 'id' => 'annas', 'component' => 'cta', 'props' => ['heading' => 'Neu']],
      ['op' => 'remove_section', 'id' => $hero],
      ['op' => 'reorder', 'order' => array_reverse(array_column($opened['document']['sections'], 'id'))],
    ] as $change) {
      $row = $this->edit($anna, $de, $channel, ++$seq, $opened, [$change]);
      $this->assertSame('rejected', $row['outcome'], $change['op']);
      $this->assertSame([PageDraftContent::FOLLOWS], self::reasons($row), $change['op']);
    }
    $row = $this->edit($anna, $de, $channel, ++$seq, $opened, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Willkommen']]]);
    $this->assertSame('applied', $row['outcome'], (string) $row['reason']);
    $this->act($anna, $de, $channel, ++$seq, $opened['draft'], DraftKind::RECORD);
    $this->assertSame('Willkommen', $this->pages()->loadLatest($id, 'de')['schema']['sections'][0]['props']['heading']);
  }

  /**
   * S1: sections added while the translation had its own layout are not
   * dropped silently once it follows the source again.
   */
  public function testConvergingNamesTheSectionsItDrops(): void {
    $id = $this->translated();
    $this->assertTrue($this->pages()->diverge($id, 'de'));
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $row = $this->edit($anna, $de, $channel, 1, $opened, [['op' => 'add_section', 'id' => 'annas', 'component' => 'cta', 'props' => ['heading' => 'Annas Abschnitt']]]);
    $this->assertNotSame('rejected', $row['outcome'], (string) $row['reason']);
    $this->assertTrue($this->pages()->converge($id, 'de'));

    $record = $this->act($anna, $de, $channel, 2, $opened['draft'], DraftKind::RECORD);
    $this->assertStringContainsString('"code":"update_first"', json_encode($record));
    $this->assertTrue($this->drafts()->unrecorded($this->draftRow($opened['draft'])));

    $update = $this->act($anna, $de, $channel, 3, $opened['draft'], DraftKind::UPDATE);
    $this->assertStringContainsString('Annas Abschnitt', json_encode($update), 'The dropped text is in the answer.');
    $this->assertStringNotContainsString('refused', json_encode($this->act($anna, $de, $channel, 4, $opened['draft'], DraftKind::RECORD)));
  }

  /**
   * S2: a draft with nothing of its own shows the page as it is now.
   */
  public function testAnIdleDraftFollowsThePage(): void {
    $id = $this->translated(TRUE);
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());

    // A new English section reaches German, which follows the layout.
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][] = ['component' => 'cta', 'props' => ['heading' => 'Brand new']];
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $type = $this->container->get('aincient_core.working_copy_kinds')->get('page');
    $this->assertTrue($this->drafts()->outdated($this->draftRow($opened['draft']), $type->lifecycle->fingerprint($de)));

    $again = $this->drafts()->open($de, (int) $anna->id());
    $this->assertSame($opened['draft'], $again['draft']);
    $this->assertSame($opened['version'] + 1, $again['version']);
    $this->assertCount(3, $again['document']['sections']);
    $this->assertFalse($this->drafts()->unrecorded($this->draftRow($opened['draft'])));
    $this->assertSame($again['version'], $this->drafts()->open($de, (int) $anna->id())['version'], 'Once.');

    // With work in it the draft stays as it is.
    $hero = self::sectionId($again['document'], 0);
    $this->edit($anna, $de, $this->channel($anna), 1, $again, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Willkommen']]]);
    $schema['title'] = 'About us';
    $schema['sections'][] = ['component' => 'cta', 'props' => ['heading' => 'One more']];
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $this->assertCount(3, $this->drafts()->open($de, (int) $anna->id())['document']['sections']);
  }

  /**
   * C1: a clash names the change that clashes; the rest can be sent again.
   */
  public function testAClashNamesItsChange(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $opened = $this->open($node, $anna);
    $hero = self::sectionId($opened['document'], 0);
    $intro = self::sectionId($opened['document'], 1);
    $target = $this->target($node);
    $this->edit($ben, $target, $this->channel($ben), 1, $opened, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Ben']]]);
    $row = $this->edit($anna, $target, $this->channel($anna), 1, $opened, [
      ['op' => 'update_section', 'id' => $intro, 'props' => ['heading' => 'Anna']],
      ['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Anna']],
    ]);
    $this->assertSame('rejected', $row['outcome']);
    $reasons = json_decode($row['reason'], TRUE);
    $this->assertSame([1], array_keys($reasons));
    $this->assertSame(['conflict', ['path' => "sections/@$hero/props/heading", 'by' => 'ben', 'version' => 2]], [$reasons[1]['code'], $reasons[1]['facts']]);
    $this->assertStringContainsString('ben changed this', $reasons[1]['reason']);
  }

  /**
   * B4: however many changes a batch carries, only those that clash are named.
   */
  public function testAClashInABigBatchNamesItsChangesOnly(): void {
    $sections = [];
    for ($i = 0; $i < 40; $i++) {
      $sections[] = ['component' => 'cta', 'props' => ['heading' => "Heading $i", 'subheading' => "Text $i"]];
    }
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Long', 'sections' => $sections]);
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $opened = $this->open($node, $anna);
    $target = $this->target($node);
    $change = static fn(int $section, string $key, string $value): array => ['op' => 'update_section', 'id' => self::sectionId($opened['document'], $section), 'props' => [$key => $value]];
    $this->edit($ben, $target, $this->channel($ben), 1, $opened, [$change(3, 'heading', 'Ben'), $change(39, 'subheading', 'Ben')]);
    // As many as the front door takes: 80 fields, some typed more than once.
    $changes = [];
    for ($i = 0; $i < 200; $i++) {
      $changes[] = $change($i % 40, intdiv($i, 40) % 2 ? 'subheading' : 'heading', "Anna $i");
    }
    $clashes = [3, 79, 83, 159, 163];
    $channel = $this->channel($anna);
    $row = $this->edit($anna, $target, $channel, 1, $opened, $changes);
    $this->assertSame($clashes, array_keys(json_decode($row['reason'], TRUE)));

    // Without them the rest goes in.
    $row = $this->edit($anna, $target, $channel, 2, $opened, array_values(array_diff_key($changes, array_flip($clashes))));
    $this->assertSame('merged', $row['outcome']);
  }

  /**
   * S5: a translation with unrecorded shared work is not deleted; the page's
   * delete form says whose work goes with it.
   */
  public function testDeletingMindsUnrecordedWork(): void {
    $id = $this->translated(TRUE);
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $hero = self::sectionId($opened['document'], 0);
    $form = fn() => $this->container->get('entity.form_builder')->getForm(Node::load($id), 'delete');
    $this->assertArrayNotHasKey('aincient_shared_work', $form());

    $this->edit($anna, $de, $channel, 1, $opened, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Willkommen']]]);
    $text = (string) $this->container->get('renderer')->renderInIsolation($form()['aincient_shared_work']);
    $this->assertStringContainsString('anna', $text);

    $node = Node::load($id);
    $node->removeTranslation('de');
    try {
      $node->save();
      $this->fail('Refused.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('unsaved work in its shared draft: de', $e->getMessage());
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertTrue(Node::load($id)->hasTranslation('de'));

    // Set aside by a new draft, the translation can go.
    $row = \Drupal::database()->update('aincient_draft')->fields(['state' => 'locked'])->condition('id', $opened['draft'])->execute();
    \Drupal::database()->update('aincient_draft_document')->fields(['active_draft' => NULL])->condition('name', (string) $id)->execute();
    $this->assertSame(1, $row);
    $node = Node::load($id);
    $node->removeTranslation('de');
    $node->save();
    $this->assertFalse(Node::load($id)->hasTranslation('de'));
  }

  /**
   * An image placed only in a shared draft is in use.
   */
  public function testAnImageInASharedDraftIsInUse(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $opened = $this->open($node, $anna);
    $document = $opened['document'];
    $document['sections'][0]['props']['image'] = 'media:70';
    $this->drafts()->save($opened['draft'], $opened['version'], $document);
    $usage = $this->container->get('aincient_pages.media_usage');
    $this->assertSame(['Shared draft: About'], $usage->placements(70));
    $this->assertSame([], $usage->placements(7));

    // Another language's draft with a longer number hides nothing.
    $this->pages()->saveDraft(['title' => 'Über uns'] + $this->pages()->loadLatest((string) $node->id(), 'de')['schema'], (string) $node->id(), 'de');
    $german = $this->drafts()->open(new WorkingCopyTarget('page', (string) $node->id(), 'de'), (int) $anna->id());
    $document['sections'][0]['props']['image'] = 'media:7';
    $this->drafts()->save($german['draft'], $german['version'], $document);
    $this->assertSame(['Shared draft: About (German)'], $usage->placements(7));
    $this->assertSame(['Shared draft: About'], $usage->placements(70));

    // A locked draft is named, and holds nothing back.
    $this->assertSame([], $usage->lockedDrafts(7));
    \Drupal::database()->update('aincient_draft')->fields(['state' => 'locked'])->condition('id', $german['draft'])->execute();
    $this->assertSame([], $usage->placements(7));
    $this->assertSame(['About'], $usage->lockedDrafts(7));
    $this->assertSame([], $usage->lockedDrafts(70));
  }

  /**
   * An article's whole text is one change; a refusal for size has a code.
   */
  public function testALongArticleFitsInOneChange(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $opened = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $title = fn(int $letters): array => [['op' => 'set_meta', 'description' => str_repeat('ü', $letters)]];
    $this->assertTrue($this->intake($anna, $node, $channel, 1, $opened['draft'], 1, $title(200000))->isStored());
    $this->process($node);
    $this->assertSame('too_big', $this->intake($anna, $node, $channel, 2, $opened['draft'], 1, $title(300000))->refusal?->code);
  }

  /**
   * Who worked in a draft is known as long as its work is not in the page;
   * a locked draft keeps only its last version.
   */
  public function testCleanupKeepsWhoseWorkItIs(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $opened = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $title = 'A';
    foreach ([1, 2] as $seq) {
      $title .= 'b';
      $this->push($anna, $node, $channel, $seq, $opened['draft'], $seq, [['op' => 'set_meta', 'title' => $title]]);
    }
    $db = \Drupal::database();
    $old = \Drupal::time()->getRequestTime() - 40 * 86400;
    $db->update('aincient_op')->fields(['received' => $old, 'finished' => $old])->execute();
    $db->update('aincient_channel')->fields(['last_seen' => $old])->execute();
    $db->update('aincient_draft_version')->fields(['created' => $old])->execute();
    $cleanup = $this->container->get('aincient_core.drafts.cleanup');
    $this->assertSame([0, 0], [$cleanup->prunePool(), $cleanup->deleteChannels()]);
    $of = $this->container->get('aincient_core.drafts.progress')->of($this->target($node), $ben, DraftChannels::PERSON);
    $this->assertSame(['anna'], array_column($of['active']['people'], 'name'));

    $this->drafts()->end($opened['draft'], (int) $ben->id(), '');
    $this->assertSame(2, $cleanup->pruneVersions());
    $this->assertSame([3], array_map('intval', $db->query('SELECT [version] FROM {aincient_draft_version}')->fetchCol()));
    $this->assertSame(1, $cleanup->prunePool(), 'The last batch of a channel stays with it.');
    $this->assertNotNull($this->container->get('aincient_core.drafts.progress')->lockedOne($this->target($node), $opened['draft']));
  }

  /**
   * S4: preparing pages without the field shared drafts read fails.
   */
  public function testPreparingNeedsTheRevisionLanguage(): void {
    $preparation = $this->container->get('aincient_core.shared_drafts_preparation');
    foreach (['node_field_revision', 'node_field_data'] as $table) {
      \Drupal::database()->schema()->dropField($table, BranchField::NAME);
    }
    try {
      $preparation->prepare();
      $this->fail('Refused.');
    }
    catch (\LogicException $e) {
      $this->assertStringContainsString('database updates first', $e->getMessage());
    }
    $this->assertFalse($preparation->done());
  }

  /**
   * Two people in a translation that follows its source: the source's new
   * section, published meanwhile, is no reason to refuse either.
   */
  public function testTwoPeopleInATranslationWhoseSourceMovedOn(): void {
    $id = $this->translated(TRUE);
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    [$annas, $bens] = [$this->channel($anna), $this->channel($ben)];
    $section = fn(int $i, string $heading): array => [['op' => 'update_section', 'id' => self::sectionId($opened['document'], $i), 'props' => ['heading' => $heading]]];
    $this->assertSame('applied', $this->edit($anna, $de, $annas, 1, $opened, $section(0, 'Eins'))['outcome']);

    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][] = ['component' => 'cta', 'props' => ['heading' => 'Brand new']];
    $this->assertNotNull($this->pages()->publish($id, $schema));

    $row = $this->edit($ben, $de, $bens, 1, $opened, $section(1, 'Zwei'));
    $this->assertSame('merged', $row['outcome'], (string) $row['reason']);
    $document = $this->document($opened['draft'], (int) $row['result_version']);
    $this->assertSame(['Eins', 'Zwei'], array_map(static fn(array $s): string => $s['props']['heading'], $document['sections']));
  }

  /**
   * The entries of a list come from the source too; their text does not.
   */
  public function testATranslationTakesNoNewListEntry(): void {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Help', 'sections' => [
      ['id' => 'faq001', 'component' => 'faq', 'props' => ['heading' => 'FAQ', 'questions' => [['id' => 'q001', 'question' => 'Who?', 'answer' => 'Us.'], ['id' => 'q002', 'question' => 'Why?', 'answer' => 'Because.']]]],
    ]]);
    $this->assertNotNull($this->pages()->saveDraft(['title' => 'Hilfe'] + $this->pages()->loadLatest($id, 'de')['schema'], $id, 'de'));
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $rows = $opened['document']['sections'][0]['props']['questions'];
    $rows[0]['question'] = 'Wer?';
    $change = fn(array $items): array => [['op' => 'update_section', 'id' => 'faq001', 'rows' => 'replace', 'props' => ['questions' => $items]]];
    $row = $this->edit($anna, $de, $channel, 1, $opened, $change([...$rows, ['id' => 'q003', 'question' => 'Neu?', 'answer' => 'Ja.']]));
    $this->assertSame([PageDraftContent::FOLLOWS], self::reasons($row));
    $this->assertNotSame('rejected', $this->edit($anna, $de, $channel, 2, $opened, $change($rows))['outcome']);
    $this->act($anna, $de, $channel, 3, $opened['draft'], DraftKind::RECORD);
    $this->assertSame('Wer?', $this->pages()->loadLatest($id, 'de')['schema']['sections'][0]['props']['questions'][0]['question']);
  }

  /**
   * Layout settings of a following translation are the source's: a source that
   * stores none does not block the save, and changing one is refused at once.
   */
  public function testLayoutSettingsOfATranslationAreTheSources(): void {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Home', 'sections' => [
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Welcome', 'variant' => 'centered']],
      ['id' => 'cta001', 'component' => 'cta', 'props' => ['heading' => 'Intro', 'subheading' => 'Who we are']],
    ]]);
    // Saved before the component had variants.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->load($id);
    $structure = json_decode($node->get('field_page_structure')->value, TRUE);
    unset($structure['slots'][0]['variant']);
    $node->set('field_page_structure', json_encode($structure))->save();
    $this->assertArrayNotHasKey('variant', $this->pages()->loadLatest($id)['schema']['sections'][0]['props']);
    $this->assertNotNull($this->pages()->saveDraft(['title' => 'Start'] + $this->pages()->loadLatest($id, 'de')['schema'], $id, 'de'));

    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    foreach ([['variant' => 'split'], ['anchor' => 'oben'], ['tone' => 'inverted']] as $i => $props) {
      $row = $this->edit($anna, $de, $channel, $i + 1, $opened, [['op' => 'update_section', 'id' => 'hero01', 'props' => $props]]);
      $this->assertSame([PageDraftContent::FOLLOWS], self::reasons($row), json_encode($props));
    }
    $row = $this->edit($anna, $de, $channel, 4, $opened, [['op' => 'update_section', 'id' => 'cta001', 'props' => ['heading' => 'Einleitung']]]);
    $this->assertNotSame('rejected', $row['outcome'], (string) $row['reason']);
    $answer = $this->act($anna, $de, $channel, 5, $opened['draft'], DraftKind::RECORD);
    $page = $this->pages()->loadLatest($id, 'de')['schema'];
    $this->assertSame('Einleitung', $page['sections'][1]['props']['heading'], json_encode($answer));
  }

  /**
   * The site's rules drop a section or rows of the source: the translation
   * keeps them, as the source does, and can be saved.
   */
  public function testATranslationKeepsWhatTheRulesWouldDrop(): void {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Home', 'sections' => [
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Welcome']],
      ['id' => 'cta001', 'component' => 'cta', 'props' => ['heading' => 'Intro', 'subheading' => 'Who we are']],
      ['id' => 'slid01', 'component' => 'slides', 'props' => ['slides' => [['id' => 's001', 'heading' => 'One'], ['id' => 's002', 'heading' => 'Two']]]],
    ]]);
    // A pack was removed, and a limit lowered.
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $structure = json_decode($node->get('field_page_structure')->value, TRUE);
    $structure['slots'][1]['component'] = 'gone:cta';
    $content = json_decode($node->get('field_page_content')->value, TRUE);
    foreach (range(3, 9) as $n) {
      $content['slots']['slid01']['slides'][] = ['id' => "s00$n", 'heading' => "Slide $n"];
    }
    $node->set('field_page_structure', json_encode($structure))->set('field_page_content', json_encode($content))->save();
    $this->assertNotNull($this->pages()->saveDraft(['title' => 'Start'] + $this->pages()->loadLatest($id, 'de')['schema'], $id, 'de'));
    $before = $this->pages()->loadLatest($id, 'de')['schema']['sections'];
    $this->assertSame(['gone:cta', 9], [$before[1]['component'], count($before[2]['props']['slides'])]);

    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $row = $this->edit($anna, $de, $channel, 1, $opened, [
      ['op' => 'update_section', 'id' => 'hero01', 'props' => ['heading' => 'Willkommen']],
      ['op' => 'set_meta', 'description' => '[node:summary]'],
    ]);
    $this->assertNotSame('rejected', $row['outcome'], (string) $row['reason']);
    $draft = $this->document($opened['draft'], 2)['sections'];
    $this->assertSame(['gone:cta', 9], [$draft[1]['component'], count($draft[2]['props']['slides'])]);
    // An entry past the limit is not changed without a word.
    $slides = $draft[2]['props']['slides'];
    $slides[8]['heading'] = 'Neun';
    $row = $this->edit($anna, $de, $channel, 2, ['version' => 2] + $opened, [['op' => 'update_section', 'id' => 'slid01', 'rows' => 'replace', 'props' => ['slides' => $slides]]]);
    $this->assertSame([PageDraftContent::OVER_LIMIT], self::reasons($row));
    $answer = $this->act($anna, $de, $channel, 3, $opened['draft'], DraftKind::RECORD);
    $after = $this->pages()->loadLatest($id, 'de')['schema']['sections'];
    $this->assertSame('Willkommen', $after[0]['props']['heading'], json_encode($answer));
  }

  /**
   * What the store adds to a new image in a panel is no loss.
   */
  public function testAPanelImageWithoutFitIsSaved(): void {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Help', 'sections' => [
      ['id' => 'acc001', 'component' => 'accordion', 'props' => ['heading' => 'A', 'panels' => [['id' => 'p001', 'label' => 'One', 'blocks' => []]]]],
    ]]);
    $anna = $this->editor('anna');
    $target = new WorkingCopyTarget('page', $id, 'en');
    $opened = $this->drafts()->open($target, (int) $anna->id());
    $channel = $this->channel($anna);
    foreach ([['caption' => 'Shop'], ['caption' => 'The shop']] as $i => $props) {
      $row = $this->edit($anna, $target, $channel, $i + 1, ['version' => $i + 1] + $opened, [['op' => 'update_section', 'id' => 'acc001', 'rows' => 'replace', 'props' => ['panels' => [['id' => 'p001', 'label' => 'One', 'blocks' => [['component' => 'image', 'props' => $props]]]]]]]);
      $this->assertNotSame('rejected', $row['outcome'], (string) $row['reason']);
    }
    $answer = $this->act($anna, $target, $channel, 3, $opened['draft'], DraftKind::RECORD);
    $props = $this->pages()->loadLatest($id)['schema']['sections'][0]['props'];
    $this->assertSame('The shop', $props['panels'][0]['blocks'][0]['props']['caption'] ?? NULL, json_encode([$answer, $props]));
  }

  /**
   * A title the page cannot hold is refused where it is typed.
   */
  public function testATitleThatIsTooLongIsRefused(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $opened = $this->open($node, $anna);
    $row = $this->edit($anna, $this->target($node), $this->channel($anna), 1, $opened, [
      ['op' => 'set_meta', 'description' => 'Fine'],
      ['op' => 'set_meta', 'title' => str_repeat('ü', 256)],
    ]);
    $this->assertSame([1 => ['code' => 'title_too_long', 'reason' => 'A title can have at most 255 characters.', 'facts' => ['max' => 255]]], json_decode($row['reason'], TRUE));
    $row = $this->edit($anna, $this->target($node), $this->channel($anna), 1, $opened, [['op' => 'set_teaser', 'title' => str_repeat('ü', 256)]]);
    $this->assertSame(['A title can have at most 255 characters.'], self::reasons($row));
  }

  /**
   * After an update from page that dropped all of somebody's work, nobody
   * has unsaved work in the draft.
   */
  public function testNobodyHasWorkThatWasDropped(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $opened = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $this->edit($anna, $target, $channel, 1, $opened, [['op' => 'set_meta', 'title' => 'Annas']]);
    $this->assertNotNull($this->pages()->saveDraft(['title' => 'The page wins'] + $this->pages()->loadLatest($id)['schema'], $id));
    $this->act($anna, $target, $channel, 2, $opened['draft'], DraftKind::UPDATE);
    $draft = $this->draftRow($opened['draft']);
    $this->assertFalse($this->drafts()->unrecorded($draft));
    $this->assertSame((int) $draft['version'], (int) $draft['recorded_version']);
  }

  /**
   * Work in the draft of a language the site no longer has does not hold up
   * the page for ever.
   */
  public function testARemovedLanguageDoesNotBlockThePage(): void {
    $id = $this->translated(TRUE);
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $opened = $this->drafts()->open($de, (int) $anna->id());
    $this->edit($anna, $de, $this->channel($anna), 1, $opened, [['op' => 'set_meta', 'title' => 'Annas']]);
    // As a config import does it, past the form that refuses.
    $german = ConfigurableLanguage::load('de');
    $german->setSyncing(TRUE);
    $german->delete();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertNotNull($this->pages()->publish($id, ['title' => 'About us'] + $this->pages()->loadLatest($id)['schema']));
  }

}
