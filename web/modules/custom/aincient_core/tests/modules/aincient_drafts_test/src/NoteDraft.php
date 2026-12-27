<?php

declare(strict_types=1);

namespace Drupal\aincient_drafts_test;

use Drupal\aincient_core\WorkingCopy\WorkingCopyAccessInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyApplyResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyBase;
use Drupal\aincient_core\WorkingCopy\WorkingCopyContentInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormat;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRecordResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;

/**
 * TEST ONLY: a made-up kind of document (0648), to prove the engine needs no
 * page: a note has a title and a text, lives in one small table under a name in
 * words, and has no variants. Its one change is
 * `{op: 'set', field: 'title'|'text', value: string}`; a title is cut at 20
 * characters.
 */
final class NoteDraft implements WorkingCopyContentInterface, WorkingCopyLifecycleInterface, WorkingCopyAccessInterface {

  public const KIND = 'note';

  public const FORMAT = 'note/2';

  private const TITLE_MAX = 20;

  public function __construct(private readonly Connection $database) {}

  public function formats(): WorkingCopyFormats {
    return new WorkingCopyFormats(self::KIND, [
      new WorkingCopyFormat('note/1', '0.1', 'A title and a body.'),
      new WorkingCopyFormat(self::FORMAT, '0.2', 'The body is called text.', static fn(array $note): array => ['title' => $note['title'], 'text' => $note['body']]),
    ]);
  }

  /**
   * Save the note past shared drafts, as another tool would.
   */
  public function write(string $name, array $document): void {
    $this->database->merge('aincient_drafts_test_note')
      ->key('name', $name)
      ->insertFields(['name' => $name, 'document' => json_encode($document), 'revision' => 1])
      ->updateFields(['document' => json_encode($document)])
      ->expression('revision', '[revision] + 1')
      ->execute();
  }

  public function apply(WorkingCopyTarget $target, array $document, array $ops, bool $machine = FALSE): WorkingCopyApplyResult {
    $refused = [];
    foreach ($ops as $i => $op) {
      if (($op['op'] ?? '') !== 'set' || !in_array($op['field'] ?? '', ['title', 'text'], TRUE) || !is_string($op['value'] ?? NULL)) {
        $refused[$i] = new WorkingCopyRefusal('note_fields', 'A note has a title and a text.', ['fields' => ['title', 'text']]);
        continue;
      }
      $document[$op['field']] = $op['value'];
    }
    $valid = $this->validate($target, $document);
    return new WorkingCopyApplyResult($valid, $refused, $valid === $document);
  }

  public function named(array $ops, array $typed, array $was, array $now): array {
    return $ops;
  }

  public function validate(WorkingCopyTarget $target, array $document, ?array $like = NULL): array {
    return ['title' => mb_substr((string) ($document['title'] ?? ''), 0, self::TITLE_MAX), 'text' => (string) ($document['text'] ?? '')];
  }

  public function describe(array $before, array $after): array {
    $said = [];
    foreach (array_diff_assoc($after, $before) as $field => $text) {
      $said[] = ['label' => ucfirst($field), 'text' => $text];
    }
    return $said;
  }

  public function isLongText(string $path): bool {
    return $path === 'text';
  }

  public function writtenFor(string $path): ?string {
    return NULL;
  }

  public function fieldName(array $document, string $path): ?string {
    return NULL;
  }

  public function present(array $document): array {
    return $document;
  }

  /**
   * A note can be named in capitals too; its one name is in small letters.
   */
  public function canonical(WorkingCopyTarget $target): ?WorkingCopyTarget {
    $name = strtolower($target->name);
    $row = $target->variant === '' ? $this->row($name) : NULL;
    return $row === NULL || $row['paused'] ? NULL : new WorkingCopyTarget(self::KIND, $name);
  }

  public function loadBase(WorkingCopyTarget $target): WorkingCopyBase {
    $row = $this->row($target->name) ?? throw new \InvalidArgumentException('No such note.');
    return new WorkingCopyBase(json_decode($row['document'], TRUE), 'r' . $row['revision']);
  }

  public function fingerprint(WorkingCopyTarget $target): string {
    $row = $this->row($target->name);
    return $row === NULL ? self::GONE : 'r' . $row['revision'];
  }

  public function gone(WorkingCopyTarget $target, string $baseFingerprint = ''): bool {
    return $this->row($target->name) === NULL;
  }

  public function paused(WorkingCopyTarget $target): bool {
    return (bool) ($this->row(strtolower($target->name))['paused'] ?? FALSE);
  }

  public function accessWhilePaused(WorkingCopyTarget $target): ?WorkingCopyTarget {
    return new WorkingCopyTarget(self::KIND, strtolower($target->name));
  }

  public function written(WorkingCopyTarget $target): bool {
    return (int) ($this->row($target->name)['revision'] ?? 0) > 0;
  }

  public function versions(WorkingCopyTarget $target): array {
    return [];
  }

  public function version(WorkingCopyTarget $target, int $id, array $current): ?array {
    return NULL;
  }

  public function explain(string $state): string {
    return match ($state) {
      self::DELETED => 'The note was thrown away.',
      self::PAUSED => 'The note is put aside.',
      self::UNWRITTEN => 'Nobody has written this note yet.',
    };
  }

  public function create(WorkingCopyTarget $target, array $context = []): WorkingCopyRecordResult {
    return $this->save($target, ['title' => $target->name, 'text' => '']);
  }

  public function record(WorkingCopyTarget $target, array $document, string $baseFingerprint, array $context = []): WorkingCopyRecordResult {
    return $this->fingerprint($target) === $baseFingerprint ? $this->save($target, $document) : WorkingCopyRecordResult::refused(new WorkingCopyRefusal(WorkingCopyRefusal::SAVED_MEANWHILE, 'The note was saved meanwhile.'));
  }

  public function access(WorkingCopyTarget $target, AccountInterface $account, string $operation): AccessResultInterface {
    return AccessResult::allowedIf($this->mayDraft($account));
  }

  public function closed(WorkingCopyTarget $target, AccountInterface $account): ?WorkingCopyRefusal {
    return NULL;
  }

  public function mayDraft(AccountInterface $account): bool {
    return $account->hasPermission('edit test notes');
  }

  /**
   * @return array{name: string, document: string, revision: string, saved_by: string, paused: string}|null
   */
  public function row(string $name): ?array {
    return $this->database->query('SELECT * FROM {aincient_drafts_test_note} WHERE [name] = :name', [':name' => $name])->fetchAssoc() ?: NULL;
  }

  private function save(WorkingCopyTarget $target, array $document): WorkingCopyRecordResult {
    $this->write($target->name, $document);
    $this->database->update('aincient_drafts_test_note')->fields(['saved_by' => (int) \Drupal::currentUser()->id()])->condition('name', $target->name)->execute();
    return WorkingCopyRecordResult::recorded($this->loadBase($target));
  }

}
