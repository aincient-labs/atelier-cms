<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\Access\DraftGate;
use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;

/**
 * An agent's edits, written into a shared draft by the server itself (0655):
 * the chat's today, an MCP client's later. They were written on the version the
 * agent was shown, so they are merged with what others changed since, through
 * the same door as everybody's ({@see DraftWriter}), and the agent hears what
 * really became of them. An edit that is refused is left out and reported; the
 * others go in.
 */
final class DraftAgent {

  /**
   * How often the edits are tried again when this agent's own channel is busy.
   */
  private const TRIES = 5;

  /**
   * Refusals of the front door that another try may not meet.
   */
  private const AGAIN = [WorkingCopyRefusal::WAITING, WorkingCopyRefusal::BUSY, WorkingCopyRefusal::CHANNEL];

  public function __construct(
    private readonly WorkingCopyKinds $kinds,
    private readonly DraftStore $store,
    private readonly DraftChannels $channels,
    private readonly DraftWriter $writer,
    private readonly DraftPeople $people,
    private readonly DraftGate $gate,
  ) {}

  /**
   * The draft's document as an editor works with it now, or why $sender cannot
   * write in it.
   *
   * @return array{version: int, format: string, document: array}|WorkingCopyRefusal
   */
  public function read(DraftSender $sender, WorkingCopyTarget $target, int $draft): array|WorkingCopyRefusal {
    $type = $this->kinds->get($target->kind);
    $canonical = $type?->lifecycle->canonical($target);
    $row = $this->store->draft($draft);
    if ($type === NULL || $canonical === NULL || $row === NULL || !$this->store->isOf($row, $canonical)) {
      return new WorkingCopyRefusal(WorkingCopyRefusal::REOPEN, 'No such draft of this document. Open it again.');
    }
    if (!$this->gate->mayEdit($type, $canonical, $sender)) {
      return DraftGate::mayNot($type, $canonical, $sender->account);
    }
    if ($row['state'] !== 'active') {
      return $this->people->locked($row);
    }
    try {
      $opened = $this->store->open($canonical, $sender->id());
    }
    catch (WorkingCopyFormatException $e) {
      return new WorkingCopyRefusal(WorkingCopyRefusal::UNREADABLE, $e->getMessage());
    }
    if ($opened['draft'] !== $draft) {
      // Locked just now, and there is a new one: that is another piece of work.
      return $this->people->locked($this->store->draft($draft) ?? $row);
    }
    return ['version' => $opened['version'], 'format' => $opened['format'], 'document' => $type->content->present($opened['document'])];
  }

  /**
   * Write $ops into the draft.
   *
   * @param string $agent
   *   What kind of agent it is ("chat"): shown beside its person's name.
   * @param int|null $seen
   *   The version the agent wrote them on; NULL: the newest one.
   *
   * @return array{before: array|null, after: array|null, expected: array|null, version: int|null, written: list<array>, refused: list<array{op: array, refusal: WorkingCopyRefusal}>, stopped: WorkingCopyRefusal|null, pending: bool}
   *   `before`/`after`: the document around the write; what others changed in
   *   the same moment can be in it. `written`: the ops that went in, each
   *   naming what it changed by id. `stopped`: nothing can be written in this
   *   draft now, so the agent should not try the next edit either. `expected`:
   *   what the edits that went in make of what the agent was shown; where
   *   `after` differs others changed it, and the agent should be told, as it
   *   writes on `version` from then on. `pending`: they are stored, not in the
   *   document yet, and must not be sent again.
   */
  public function edit(DraftSender $sender, string $agent, WorkingCopyTarget $target, int $draft, array $ops, ?int $seen = NULL): array {
    $given = $left = array_values($ops);
    $out = ['before' => NULL, 'after' => NULL, 'expected' => NULL, 'version' => NULL, 'written' => [], 'refused' => [], 'stopped' => NULL, 'pending' => FALSE];
    $refuse = static function (WorkingCopyRefusal $why) use (&$out, &$left, $given): void {
      foreach (array_keys($left) as $i) {
        $out['refused'][] = ['op' => $given[$i], 'refusal' => $why];
      }
    };
    $stop = static function (WorkingCopyRefusal $why) use (&$out, $refuse): array {
      $refuse($why);
      return ['stopped' => $why] + $out;
    };
    $shown = NULL;
    [$channel, $seq] = $this->channels->agentLine($sender->id(), $agent);
    for ($try = 0; $left !== [] && $try < self::TRIES; $try++) {
      $now = $this->read($sender, $target, $draft);
      if ($now instanceof WorkingCopyRefusal) {
        return $stop($now);
      }
      $out['before'] ??= $now['document'];
      [$out['after'], $out['version']] = [$now['document'], $now['version']];
      $content = $this->kinds->get($target->kind)->content;
      if ($shown === NULL) {
        $seen ??= $now['version'];
        $stored = $this->store->document($draft, $seen);
        if ($stored === NULL) {
          // It may have been long ago; what it was shown is not known any more.
          $out['expected'] = [];
          $refuse(DraftIntake::versionGone($seen));
          return $out;
        }
        $out['expected'] = $shown = $content->present($stored);
        // A number means what stood there when it was shown.
        $left = $content->named($left, $shown, $shown, $shown);
      }
      if ($channel === NULL) {
        return $stop(new WorkingCopyRefusal(WorkingCopyRefusal::RATE, 'Too many channels were opened in the last hour. Try again later.'));
      }
      $sent = $this->writer->send($sender, $target, [
        'channel' => $channel,
        'seq' => ++$seq,
        'draft' => $draft,
        'base_version' => $seen,
        'format' => $now['format'],
        'changes' => array_values($left),
      ], TRUE);
      if ($sent['refusal'] !== NULL) {
        if (!in_array($sent['refusal']->code, self::AGAIN, TRUE)) {
          return $stop($sent['refusal']);
        }
        // Another turn of the same person's agent writes on it.
        [$channel, $seq] = $this->channels->agentLine($sender->id(), $agent, TRUE);
        continue;
      }
      if ($sent['status'] !== 200) {
        // Stored, but not judged yet; it will be, so it is not sent twice.
        return ['pending' => TRUE] + $stop(new WorkingCopyRefusal(WorkingCopyRefusal::WAITING, 'The edits are stored and go in by themselves soon. Do not send them again.'));
      }
      $answer = $sent['answer'];
      $refused = array_filter($answer['changes'], static fn(array $c): bool => $c['result'] === 'rejected');
      if ($refused === []) {
        $then = $this->read($sender, $target, $draft);
        if (!$then instanceof WorkingCopyRefusal) {
          [$out['after'], $out['version']] = [$then['document'], $then['version']];
        }
        $out['written'] = $content->named(array_values($left), $shown, $now['document'], $out['after']);
        $out['expected'] = $this->gate->as($sender, static fn(): array => $content->present($content->apply($target, $stored, $out['written'], TRUE)->document));
        $left = [];
        break;
      }
      if ($answer['locked']) {
        return $stop($this->people->locked($this->store->draft($draft) ?? []));
      }
      $why = static fn(array $c): WorkingCopyRefusal => new WorkingCopyRefusal((string) ($c['code'] ?? WorkingCopyRefusal::RULE), (string) ($c['reason'] ?? ''), (array) ($c['facts'] ?? []));
      $first = $why(reset($refused));
      if ($first->code === WorkingCopyRefusal::WATCHING || $first->code === WorkingCopyRefusal::NOT_ALLOWED) {
        return $stop($first);
      }
      // All or nothing: what is fine itself is sent again without the others.
      $own = array_filter($refused, static fn(array $c): bool => ($c['code'] ?? '') !== WorkingCopyRefusal::WITH_OTHERS) ?: $refused;
      $sentAs = array_keys($left);
      foreach ($own as $i => $change) {
        $out['refused'][] = ['op' => $given[$sentAs[$i]], 'refusal' => $why($change)];
        unset($left[$sentAs[$i]]);
      }
      // Each round leaves at least one out, so this is no endless loop.
      $try--;
    }
    $refuse(new WorkingCopyRefusal(WorkingCopyRefusal::BUSY, 'Too much is going on in this draft. Try again.'));
    return $out;
  }

}
