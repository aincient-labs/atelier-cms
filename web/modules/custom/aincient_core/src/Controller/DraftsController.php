<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Controller;

use Drupal\aincient_core\WorkingCopy\Access\DraftGate;
use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftLogin;
use Drupal\aincient_core\WorkingCopy\Access\DraftPens;
use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\Access\DraftProgress;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftAnswers;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftDeferred;
use Drupal\aincient_core\WorkingCopy\Engine\DraftCreation;
use Drupal\aincient_core\WorkingCopy\Engine\DraftNotWrittenException;
use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\aincient_core\WorkingCopy\Engine\DraftProcessor;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\Engine\DraftWriter;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The shared drafts endpoints (docs/shared-drafts.md, plans/shared-drafts.md
 * M2): open a channel, create a translation, open a page's draft, push a
 * batch, read answers.
 *
 * Every answer is JSON and `Cache-Control: no-store`. A refusal is
 * `{error, code, facts?}` with its status: 400 · 403 · 404 · 409 · 429, and 503
 * with `Retry-After: 1` when the channel's other request is in the front
 * door right now (0629).
 */
final class DraftsController implements ContainerInjectionInterface {

  /**
   * What clients and this server speak: which requests there are, and what
   * their bodies and answers hold. Every request names it in the header
   * {@see self::PROTOCOL_HEADER}; another one is refused with the code
   * `protocol`, before anything else is read. The number goes up when a client
   * from before a change would misread an answer or be misread; a new code, fact
   * or optional key needs none. The console's is in chat-ui `draft-channel.ts`.
   */
  public const PROTOCOL = '1';

  public const PROTOCOL_HEADER = 'X-Atelier-Drafts';

  /**
   * How many answers one status call returns.
   */
  private const STATUS_LIMIT = 50;

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly DraftLogin $login,
    private readonly WorkingCopyKinds $kinds,
    private readonly DraftChannels $channels,
    private readonly DraftStore $store,
    private readonly DraftWriter $writer,
    private readonly DraftProcessor $processor,
    private readonly DraftAnswers $answers,
    private readonly DraftDeferred $deferred,
    private readonly DraftPolicy $policy,
    private readonly LoggerInterface $logger,
    private readonly DraftGrants $grants,
    private readonly DraftCreation $creation,
    private readonly DraftProgress $progress,
    private readonly DraftPens $pens,
    private readonly DraftPeople $people,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('current_user'),
      $container->get('aincient_core.drafts.login'),
      $container->get('aincient_core.working_copy_kinds'),
      $container->get('aincient_core.drafts.channels'),
      $container->get('aincient_core.drafts.store'),
      $container->get('aincient_core.drafts.writer'),
      $container->get('aincient_core.drafts.processor'),
      $container->get('aincient_core.drafts.answers'),
      $container->get('aincient_core.drafts.deferred'),
      $container->get('aincient_core.drafts.policy'),
      $container->get('logger.channel.aincient_core'),
      $container->get('aincient_core.drafts.grants'),
      $container->get('aincient_core.drafts.creation'),
      $container->get('aincient_core.drafts.progress'),
      $container->get('aincient_core.drafts.pens'),
      $container->get('aincient_core.drafts.people'),
    );
  }

  /**
   * Route access (m2-4): signed in (the route) and able to draft some kind
   * of target, so an account that may edit nothing cannot open channels.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    foreach ($this->kinds->all() as $type) {
      if ($type->access->mayDraft($account)) {
        return AccessResult::allowed()->cachePerPermissions();
      }
    }
    return AccessResult::neutral('You may not edit drafts.')->cachePerPermissions();
  }

  /**
   * POST {kind?: person|machine, type?: string} → 201 {channel, kind}.
   *
   * The kind comes from the login method (0630): a browser session is a
   * person unless it asks to be a machine (which only narrows); a token or
   * OAuth login is always a machine.
   */
  public function channel(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    if ($body === NULL) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'Send a JSON object.');
    }
    $asked = $body['kind'] ?? DraftChannels::PERSON;
    if ($asked !== DraftChannels::PERSON && $asked !== DraftChannels::MACHINE) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'kind is person or machine.');
    }
    $kind = $this->isPerson($request) ? $asked : DraftChannels::MACHINE;
    $type = is_string($body['type'] ?? NULL) ? $body['type'] : ($kind === DraftChannels::PERSON ? 'editor' : 'agent');
    $id = $this->channels->open((int) $this->currentUser->id(), $kind, $type);
    if ($id === NULL) {
      $response = self::no(429, WorkingCopyRefusal::RATE, sprintf('Too many channels: at most %d an hour per account.', $this->policy->channelsPerHour()), ['limit' => $this->policy->channelsPerHour(), 'seconds' => 3600]);
      $response->headers->set('Retry-After', '3600');
      return $response;
    }
    return self::json(['channel' => $id, 'kind' => $kind], 201);
  }

  /**
   * POST {target: {kind, name, variant}} → {target, draft, version, format, document, who}:
   * the page's active draft, started from the page when it has none. 409
   * `unwritten` when the page is not in this language yet.
   */
  public function open(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    if ($target === NULL) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'target must be {kind, name, variant}.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    if ($this->store->waits($canonical)) {
      $this->catchUp($canonical);
    }
    try {
      $opened = $this->store->open($canonical, (int) $this->currentUser->id());
    }
    catch (DraftNotWrittenException $e) {
      return self::no(409, WorkingCopyRefusal::UNWRITTEN, $e->getMessage());
    }
    catch (WorkingCopyFormatException $e) {
      return $this->unreadable($canonical, $e, $request);
    }
    // `page` names what is saved now: when it changes, the saved page did (a
    // Record, a publish), and the client reads that again to compare with.
    $page = $this->kinds->get($canonical->kind)?->lifecycle->fingerprint($canonical);
    $opened['document'] = $this->kinds->get($canonical->kind)?->content->present($opened['document']) ?? $opened['document'];
    $draft = $this->store->draft($opened['draft']);
    $who = $draft === NULL || $draft['state'] !== 'active' ? [] : ['who' => $this->who($draft, $request)];
    return self::json(['target' => self::targetArray($canonical), 'page' => $page] + $who + $this->by($body['since'] ?? NULL, $opened['draft']) + $opened);
  }

  /**
   * Who wrote since the version a tab read last, so it can tell its person who
   * replaced their words; nothing when it named no version of this draft.
   *
   * @return array{by?: list<array{name: string, you: bool, agent: bool}>}
   */
  private function by(mixed $since, int $draft): array {
    if (!is_array($since) || ($since['draft'] ?? NULL) !== $draft || !is_int($since['version'] ?? NULL)) {
      return [];
    }
    $me = (int) $this->currentUser->id();
    $by = array_map(fn(array $who): array => [
      'name' => $this->people->nameFor($who, $me),
      'you' => $who['sender'] === $me,
      'agent' => $who['machine'],
    ], $this->store->writersSince($draft, $since['version']));
    return ['by' => array_values(array_unique($by, SORT_REGULAR))];
  }

  /**
   * POST {target, draft} → {page, draft, outdated, version, locked}: whether the draft
   * the client has open moved on, and `who` is at it ({@see DraftPens::describe()}).
   * Unlike open, it never starts a draft; it only notes that the caller has it
   * open. `locked` is why that draft is no longer edited, or null.
   */
  public function look(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    $id = $body['draft'] ?? NULL;
    if ($target === NULL || !is_int($id)) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'Send {target: {kind, name, variant}, draft: id}.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    if ($this->store->waits($canonical)) {
      $this->catchUp($canonical);
    }
    $draft = $this->draftOf($canonical, $id);
    if ($draft === NULL) {
      return self::no(404, WorkingCopyRefusal::REOPEN, 'No such draft.');
    }
    $page = (string) $this->kinds->get($canonical->kind)?->lifecycle->fingerprint($canonical);
    return self::json([
      'page' => $page,
      'draft' => $id,
      // The page moved on and the draft only shows the old one: open() again.
      'outdated' => $draft['state'] === 'active' && $this->store->outdated($draft, $page),
      'version' => (int) $draft['version'],
      'locked' => $draft['state'] === 'active' ? NULL : $this->people->locked($draft),
    ] + ($draft['state'] === 'active' ? ['who' => $this->who($draft, $request)] : []));
  }

  /**
   * POST {target} → {drafts: [{draft, code, reason, facts}]}: the page's locked drafts that
   * hold work never recorded, newest first. With `draft`, that one's
   * {draft, code, reason, facts, document, changes} to read and copy from (0626); it is
   * never edited again.
   */
  public function locked(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    $id = $body['draft'] ?? NULL;
    if ($target === NULL || ($id !== NULL && !is_int($id))) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'Send {target: {kind, name, variant}} and, for one draft, its id.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    if ($id === NULL) {
      return self::json(['drafts' => array_map(fn(array $d): array => ['draft' => (int) $d['id']] + $this->people->locked($d)->toArray(), $this->progress->locked($canonical))]);
    }
    $draft = $this->progress->lockedOne($canonical, $id);
    $document = $draft === NULL ? NULL : $this->store->document($id, (int) $draft['version']);
    if ($document !== NULL) {
      $content = $this->kinds->get($canonical->kind)->content;
      try {
        // Only to look at: a locked draft is never written again.
        $document = $content->formats()->upgrade($document, (string) $draft['format']);
        $base = $this->store->baseDocument($draft);
        $base = $base === NULL ? [] : $content->formats()->upgrade($base, (string) $draft['format']);
      }
      catch (WorkingCopyFormatException $e) {
        return $this->unreadable($canonical, $e);
      }
      return self::json([
        'draft' => $id,
        'document' => $content->present($document),
        'changes' => $content->describe($base, $document),
      ] + $this->people->locked($draft)->toArray());
    }
    return self::no(404, WorkingCopyRefusal::REOPEN, 'No such locked draft, or nothing in it was left unsaved.');
  }

  /**
   * POST {target} → {versions: [{version, saved, by, state, what}]}: the
   * document's saved versions before the current one, newest first (0675).
   * With `version` and `draft`: {version, seen, document, changes, dropped},
   * what putting it into that draft would do; `seen` goes back with the batch.
   */
  public function versions(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    $id = $body['version'] ?? NULL;
    if ($target === NULL || ($id !== NULL && (!is_int($id) || !is_int($body['draft'] ?? NULL)))) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'Send {target: {kind, name, variant}} and, for one version, its id and the draft.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    $type = $this->kinds->get($canonical->kind);
    if ($id === NULL) {
      return self::json(['versions' => array_map(fn(array $v): array => [
        'version' => $v['id'],
        'saved' => $v['saved'],
        'by' => $this->people->displayName($v['uid']),
        'state' => $v['state'],
        'what' => $v['what'],
      ], $type->lifecycle->versions($canonical))]);
    }
    $draft = $this->draftOf($canonical, $body['draft']);
    if ($draft === NULL || $draft['state'] !== 'active') {
      return self::no(404, WorkingCopyRefusal::REOPEN, 'No such draft of this document. Open it again.');
    }
    $current = $this->store->document((int) $draft['id'], (int) $draft['version']);
    $found = $current === NULL ? NULL : DraftProcessor::earlier($type, $canonical, $id, $current);
    if ($found === NULL) {
      return self::refuse(404, DraftProcessor::noVersion());
    }
    return self::json([
      'version' => $id,
      'seen' => (int) $draft['version'],
      'document' => $type->content->present($found['document']),
      'changes' => $type->content->describe($current, $found['document']),
      'dropped' => $found['dropped'],
    ]);
  }

  /**
   * POST {target} → what to know before joining the page's draft (0626):
   * {@see DraftProgress::of()}. Reads only.
   */
  public function progress(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    if ($target === NULL) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'target must be {kind, name, variant}.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    return self::json($this->progress->of($canonical, $this->currentUser, $this->isPerson($request) ? DraftChannels::PERSON : DraftChannels::MACHINE));
  }

  /**
   * POST {target: {kind, name, variant}} → {target, created}: give the page a
   * translation in this language (0633), a draft revision that follows the
   * live source. 201 when made, 200 when it was there already; open comes next.
   */
  public function translate(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    if ($target === NULL) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'target must be {kind, name, variant}.');
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    $kind = $this->isPerson($request) ? DraftChannels::PERSON : DraftChannels::MACHINE;
    if (!$this->grants->mayRecord($this->currentUser, $kind)) {
      return self::refuse(403, DraftGate::machineNotGranted('create', 'create a translation'));
    }
    $result = $this->creation->create($canonical, new DraftSender($this->currentUser), $kind);
    if ($result['refusal'] !== NULL) {
      return self::refuse(409, $result['refusal']);
    }
    return self::json(['target' => self::targetArray($canonical), 'created' => $result['created']], $result['created'] ? 201 : 200);
  }

  /**
   * POST {target, channel, seq, draft, base_version, format, changes}.
   *
   * The front door, then `process(page)` without waiting: 200 with the
   * batch's answer, or 202 with it still queued when the page lock is busy;
   * then the page is processed after the response (0627) and the client
   * reads the outcome from status.
   */
  public function push(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $batch = $this->body($request);
    $target = $batch === NULL ? NULL : self::target($batch['target'] ?? NULL);
    if ($target === NULL) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'Send a JSON batch with target {kind, name, variant}.');
    }
    // The kind is the credential's (0630) on every batch, not only when the
    // channel opened: a token login may not send on a person channel.
    $channelId = $batch['channel'] ?? NULL;
    $row = is_string($channelId) ? $this->channels->get($channelId) : NULL;
    if ($row !== NULL && $row['kind'] === DraftChannels::PERSON && !$this->isPerson($request)) {
      return self::no(403, WorkingCopyRefusal::CHANNEL, 'This login sends on a machine channel. Open one.');
    }
    ['status' => $status, 'refusal' => $refusal, 'answer' => $answer] = $this->writer->send(new DraftSender($this->currentUser), $target, $batch);
    if ($refusal !== NULL) {
      $response = self::refuse($status, $refusal);
      if ($status === 503) {
        $response->headers->set('Retry-After', '1');
      }
      elseif ($status === 429) {
        $response->headers->set('Retry-After', '60');
      }
      return $response;
    }
    if ($status !== 200) {
      return self::json($answer, $status);
    }
    // Somebody who writes without a pause hardly looks: tell them here.
    $draft = $this->store->draft((int) $batch['draft']);
    return self::json($answer + ($draft === NULL || $draft['state'] !== 'active' ? [] : ['who' => $this->who($draft, $request)]));
  }

  /**
   * GET ?channel=<id>&after=<seq> → {channel, answers}: the answers to the
   * caller's own channel's batches after seq `after`, oldest first.
   *
   * Cheap first: only when the channel has a batch still queued does it try
   * to process those pages, without waiting (a busy lock answers the rows as
   * they are). Only the channel's owner may ask: reasons name people.
   */
  public function status(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $channel = $request->query->get('channel');
    if (!is_string($channel) || !$this->channels->belongsTo($channel, (int) $this->currentUser->id())) {
      return self::no(403, WorkingCopyRefusal::CHANNEL, 'That channel is not yours.');
    }
    $after = $request->query->get('after', '0');
    if (!is_string($after) || preg_match('/^\d{1,18}$/D', $after) !== 1) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'after must be a seq (a whole number).');
    }
    foreach ($this->channels->queuedTargets($channel) as $target) {
      $this->catchUp($target);
    }
    return self::json(['channel' => $channel, 'answers' => $this->answers->forChannel($channel, (int) $after, self::STATUS_LIMIT)]);
  }

  /**
   * POST {target, draft, do, who?: me|assistant} → {who}: the pen (0658).
   *
   * `do` is one of {@see DraftPens::choose()}'s choices, for the person
   * themselves or for their own agent. Only a browser session may: an agent
   * never ties a pen, its person does that for it.
   */
  public function pen(Request $request): JsonResponse {
    if ($refused = $this->other($request)) {
      return $refused;
    }
    $body = $this->body($request);
    $target = $body === NULL ? NULL : self::target($body['target'] ?? NULL);
    $id = $body['draft'] ?? NULL;
    $do = $body['do'] ?? NULL;
    $who = $body['who'] ?? 'me';
    if ($target === NULL || !is_int($id) || !in_array($do, DraftPens::CHOICES, TRUE) || !in_array($who, ['me', 'assistant'], TRUE)) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('Send {target: {kind, name, variant}, draft: id, do: %s, who: me|assistant}.', implode('|', DraftPens::CHOICES)));
    }
    if (!$this->isPerson($request)) {
      return self::no(403, WorkingCopyRefusal::NOT_GRANTED, 'Only a person can do this, for themselves or for their own assistant.', ['action' => 'pen', 'agent' => TRUE]);
    }
    $canonical = $this->editable($target);
    if ($canonical instanceof JsonResponse) {
      return $canonical;
    }
    $draft = $this->draftOf($canonical, $id);
    if ($draft === NULL) {
      return self::no(404, WorkingCopyRefusal::REOPEN, 'No such draft.');
    }
    if ($draft['state'] !== 'active') {
      return self::refuse(409, $this->people->locked($draft));
    }
    // What was sent before this choice still counts.
    $this->processor->process($canonical);
    $uid = (int) $this->currentUser->id();
    $refusal = $this->pens->choose($canonical, $id, $uid, $do, $who === 'me' ? DraftChannels::PERSON : DraftChannels::MACHINE);
    $draft = $this->store->draft($id);
    $described = $draft === NULL ? NULL : $this->pens->describe($draft, $uid, DraftChannels::PERSON);
    return $refusal === NULL
      ? self::json(['who' => $described])
      : self::refuse(409, $refusal, ['who' => $described]);
  }

  /**
   * The draft with this id, when it is one of the page's.
   */
  private function draftOf(WorkingCopyTarget $target, int $id): ?array {
    $draft = $this->store->draft($id);
    return $draft !== NULL && $this->store->isOf($draft, $target) ? $draft : NULL;
  }

  /**
   * Who is at the draft, for the caller, who has it open.
   */
  private function who(array $draft, Request $request): array {
    $kind = $this->isPerson($request) ? DraftChannels::PERSON : DraftChannels::MACHINE;
    $uid = (int) $this->currentUser->id();
    $this->pens->touch((int) $draft['id'], $uid, $kind);
    return $this->pens->describe($draft, $uid, $kind);
  }

  /**
   * The canonical name of a target the caller may edit, or the refusal.
   */
  private function editable(WorkingCopyTarget $target): WorkingCopyTarget|JsonResponse {
    $type = $this->kinds->get($target->kind);
    $canonical = $type?->lifecycle->canonical($target);
    $paused = $type === NULL ? NULL : $this->paused($type, $target);
    if ($paused !== NULL) {
      return $paused;
    }
    if ($type === NULL || $canonical === NULL) {
      return self::no(404, WorkingCopyRefusal::MISSING, 'No such document.');
    }
    if (!$type->access->access($canonical, $this->currentUser, 'update')->isAllowed()) {
      return self::refuse(403, DraftGate::mayNot($type, $canonical, $this->currentUser));
    }
    return $canonical;
  }

  /**
   * The answer for a paused target (0628), as the front door gives it: 409 to
   * whoever may edit it, 403 to anyone else; NULL
   * when the target is not paused.
   */
  private function paused(WorkingCopyKind $type, WorkingCopyTarget $target): ?JsonResponse {
    if (!$type->lifecycle->paused($target)) {
      return NULL;
    }
    $source = $type->lifecycle->accessWhilePaused($target);
    return $source !== NULL && $type->access->access($source, $this->currentUser, 'update')->isAllowed()
      ? self::no(409, WorkingCopyRefusal::PAUSED, $type->lifecycle->explain(WorkingCopyLifecycleInterface::PAUSED))
      : self::refuse(403, DraftGate::notAllowed());
  }

  /**
   * The answer to a client that speaks another protocol, or NULL. How it is
   * told (409, `error`, `code`) must never change: every version reads it.
   */
  private function other(Request $request): ?JsonResponse {
    $speaks = $request->headers->get(self::PROTOCOL_HEADER);
    return $speaks === self::PROTOCOL ? NULL : self::refuse(409, new WorkingCopyRefusal(
      WorkingCopyRefusal::PROTOCOL,
      sprintf('Every request names the drafts protocol it speaks in the header %s; this site speaks %s. After an update of the site, load it again.', self::PROTOCOL_HEADER, self::PROTOCOL),
      ['speaks' => self::PROTOCOL],
    ));
  }

  /**
   * Whether the login of this request is a person's (0630). A request with
   * no credential of its own (a sub-request) takes the main request's: a
   * sub-request made while serving a token request stays a machine. With no
   * credential anywhere (an account PHP set, e.g. from drush or a queue)
   * it is a machine: only a browser session proves a person.
   */
  private function isPerson(Request $request): bool {
    return $this->login->isPerson($request) ?? FALSE;
  }

  /**
   * The request's JSON object (`{}` and `[]` alike), or NULL.
   */
  private function body(Request $request): ?array {
    try {
      $body = json_decode($request->getContent(), TRUE, 64, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    return is_array($body) && ($body === [] || !array_is_list($body)) ? $body : NULL;
  }

  private static function target(mixed $value): ?WorkingCopyTarget {
    if (!is_array($value)) {
      return NULL;
    }
    $kind = $value['kind'] ?? NULL;
    $name = $value['name'] ?? NULL;
    $variant = $value['variant'] ?? '';
    if (is_int($name)) {
      $name = (string) $name;
    }
    if (!is_string($kind) || $kind === '' || !is_string($name) || $name === '' || !is_string($variant) || strlen($kind) > 32 || strlen($name) > 64 || strlen($variant) > 64) {
      return NULL;
    }
    return new WorkingCopyTarget($kind, $name, $variant);
  }

  /**
   * Process what waits for the page, say from a tab that was closed (0661).
   * Without waiting: on a busy page the next look, status or cron does it.
   */
  private function catchUp(WorkingCopyTarget $target): void {
    try {
      $this->processor->process($target, TRUE);
    }
    catch (\Throwable $e) {
      $this->logger->error('Shared drafts: processing @document for a batch that waited failed: @message', [
        '@document' => $target->label(),
        '@message' => $e->getMessage(),
        'exception' => $e,
      ]);
    }
  }

  private static function targetArray(WorkingCopyTarget $target): array {
    return ['kind' => $target->kind, 'name' => $target->name, 'variant' => $target->variant];
  }

  /**
   * A draft this code cannot read (0649): kept as it is, and said so. On
   * opening ($request), who may Start new also learns which draft it is.
   */
  private function unreadable(WorkingCopyTarget $target, WorkingCopyFormatException $e, ?Request $request = NULL): JsonResponse {
    $this->logger->error('Shared drafts: a draft of @document cannot be read: @message', ['@document' => $target->label(), '@message' => $e->getMessage(), 'exception' => $e->getPrevious() ?? $e]);
    $draft = $request === NULL ? NULL : $this->store->activeDraft($target);
    if ($draft === NULL || !$this->grants->mayStartNew($this->currentUser, $this->isPerson($request) ? DraftChannels::PERSON : DraftChannels::MACHINE)) {
      return self::refuse(409, $e->refusal());
    }
    return self::refuse(409, $e->refusal(['draft' => (int) $draft['id']]));
  }

  /**
   * @param array<string, mixed> $more
   *   What the answer says beside the refusal.
   */
  private static function refuse(int $status, WorkingCopyRefusal $refusal, array $more = []): JsonResponse {
    $said = $refusal->toArray();
    return self::json(['error' => $said['reason']] + array_diff_key($said, ['reason' => 1]) + $more, $status);
  }

  private static function no(int $status, string $code, string $reason, array $facts = []): JsonResponse {
    return self::refuse($status, new WorkingCopyRefusal($code, $reason, $facts));
  }

  private static function json(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
