<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Controller;

use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Utility\Crypt;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\State\StateInterface;
use Drupal\aincient_chat\Chat\ChatContext;
use Drupal\aincient_chat\Chat\ChatProcessorInterface;
use Drupal\aincient_chat\Chat\SessionThreadStore;
use Drupal\aincient_chat\Chat\StreamRelay;
use Drupal\aincient_chat\Chat\ThreadNamer;
use Drupal\aincient_chat\Chat\TurnDoor;
use Drupal\aincient_chat\Chat\TurnRecords;
use Drupal\aincient_chat\Chat\TurnReply;
use Drupal\aincient_chat\Chat\TurnRequest;
use Drupal\aincient_chat\Chat\WorkflowCatalog;
use Drupal\aincient_chat\Event\ChatEvent;
use Drupal\aincient_chat\Event\ChatEventType;
use Drupal\aincient_core\ModelRoleResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HTTP entry points for the chat layer. assistant-ui's ChatModelAdapter targets
 * these (topology §4a). The POST streams a turn as Server-Sent Events; the GET
 * lets the UI re-subscribe to a thread for long-running flows.
 */
final class ChatController extends ControllerBase {

  /**
   * The onboarding-complete State flag.
   *
   * Kept as a literal so the chat layer detects the first-run state with only
   * core services (config + state) and never has to depend on the
   * onboarding module — an unknown `aincient_onboarding` workflow id simply
   * isn't dispatched if the module isn't installed. The completion flag is set
   * for ANY connected provider, so this gate closes whichever one the user
   * picked; a pinned default chat provider (set headlessly) also counts.
   */
  private const ONBOARDING_COMPLETED = 'aincient_onboarding.completed';

  public function __construct(
    private readonly ChatProcessorInterface $processor,
    private readonly SessionThreadStore $threadStore,
    private readonly WorkflowCatalog $workflowCatalog,
    private readonly StreamRelay $streamRelay,
    private readonly StateInterface $state,
    private readonly ThreadNamer $threadNamer,
    private readonly ModelRoleResolver $roleResolver,
    private readonly ChatContext $chatContext,
    private readonly TurnDoor $turnDoor,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('aincient_chat.processor'),
      $container->get('aincient_chat.thread_store'),
      $container->get('aincient_chat.workflow_catalog'),
      $container->get('aincient_chat.stream_relay'),
      $container->get('state'),
      $container->get('aincient_chat.thread_namer'),
      $container->get('aincient_core.model_role_resolver'),
      $container->get('aincient_chat.chat_context'),
      $container->get('aincient_chat.turn_door'),
      $container->get('uuid'),
    );
  }

  /**
   * POST /atelier/chat — run a turn, stream typed events as SSE.
   */
  public function chat(Request $request): StreamedResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $message = trim((string) ($payload['message'] ?? ''));
    $threadId = (string) ($payload['thread_id'] ?? '');
    if ($threadId === '') {
      $threadId = 'thr_' . Crypt::randomBytesBase64(9);
    }
    $flow = isset($payload['flow']) && $payload['flow'] !== '' ? (string) $payload['flow'] : NULL;

    // The user's workflow pick for a NEW conversation. Gate it against the
    // admin-exposed catalog here, before it enters the stream: an id the
    // admin didn't expose is dropped (the dispatcher then runs the default).
    $workflow = isset($payload['workflow']) && $payload['workflow'] !== '' ? (string) $payload['workflow'] : NULL;
    if ($workflow !== NULL && $this->workflowCatalog->resolve($workflow) !== $workflow) {
      $workflow = NULL;
    }

    $clientContext = ['variables' => $this->chatContext->variables($payload)];

    // First-run guard: with no usable Anthropic key (and onboarding not yet
    // completed), force the deterministic onboarding flow regardless of the
    // typed message or the user's workflow pick — the agent can't run without a
    // key, so AI setup can't be skipped. An operator who set the key via env is
    // already configured and never sees this.
    if ($this->needsOnboarding()) {
      $flow = 'onboarding';
      $workflow = NULL;
    }

    $uid = (int) $this->currentUser()->id();

    // Image attachments arrive as `context:<id>` refs (DECISIONS 0347): they
    // are described once the turn is accepted. Whether this person may say
    // something here, and now, is decided at the door ({@see TurnDoor}).
    $refs = is_array($payload['context_refs'] ?? NULL) ? array_values(array_filter($payload['context_refs'], is_string(...))) : [];
    $turn = $this->turnRequest($payload, $threadId, $message, $refs);

    // Resource homing (studio-navigation.md §3.4): a page/audit turn on a saved
    // node carries its identity so the thread homes to that resource. Stamped
    // AFTER the turn (the session may not exist until the first message runs);
    // home-once semantics live in the store, so re-sending is harmless.
    $workingNode = NULL;
    $wn = $payload['working_node'] ?? NULL;
    if (is_array($wn) && !empty($wn['nid'])) {
      $workingNode = [
        'nid' => (int) $wn['nid'],
        'langcode' => trim((string) ($wn['langcode'] ?? '')),
        'doc' => ($wn['doc'] ?? NULL) === 'block' ? 'block' : 'page',
      ];
    }
    // A page or block nobody saved exists only as this thread: which of the two
    // is stamped after the turn as well.
    $composes = in_array($payload['composes'] ?? NULL, ['page', 'block'], TRUE) ? $payload['composes'] : NULL;

    $processor = $this->processor;
    $relay = $this->streamRelay;
    $threadStore = $this->threadStore;
    $namer = $this->threadNamer;
    $response = new StreamedResponse(static function () use ($processor, $relay, $threadStore, $namer, $message, $threadId, $flow, $workflow, $clientContext, $turn, $workingNode, $composes, $uid): void {
      // A closed tab does not break the turn off in the middle: it ends as it
      // should, and the answer is there on the next visit. Stop ends it.
      ignore_user_abort(TRUE);
      // Disable PHP output buffering so each frame flushes immediately.
      while (ob_get_level() > 0) {
        ob_end_flush();
      }

      if ($message === '') {
        echo ChatEvent::error('Empty message.')->toSseFrame();
        echo ChatEvent::done(['thread_id' => $threadId])->toSseFrame();
        flush();
        return;
      }

      // Arm the side channel: the FlowDrop turn blocks the generator while it
      // runs, but its per-node events fire in this same request — subscribers
      // push them straight onto the stream between yields.
      $relay->arm(static function (ChatEvent $event): void {
        echo $event->toSseFrame();
        flush();
      });
      $began = FALSE;
      try {
        foreach ($processor->processTurn($message, $threadId, $flow, $workflow, $clientContext, $turn) as $event) {
          $began = $began || ($event->type === ChatEventType::TURN && $event->data['state'] === TurnRecords::ACCEPTED);
          echo $event->toSseFrame();
          flush();
        }
        // One that was not let in changes nothing about the conversation.
        if (!$began) {
          return;
        }
        // The turn created/reused the session — now home the thread to its
        // resource (no-op if already homed, or if the turn made no session).
        if ($workingNode !== NULL) {
          $threadStore->setWorkingNode($threadId, $uid, $workingNode['nid'], $workingNode['langcode'], $workingNode['doc']);
        }
        if ($composes !== NULL) {
          $threadStore->setComposes($threadId, $uid, $composes);
        }
        // The studio names the thread after its FIRST exchange (study 02,
        // Plate 8) — one small FAST-role call, after the reply has already
        // streamed so it never delays the answer. No-op once named; every
        // failure leaves the raw-first-message fallback in place.
        $title = $namer->maybeName($threadId, $uid);
        if ($title !== NULL) {
          echo ChatEvent::threadTitle($threadId, $title)->toSseFrame();
          flush();
        }
      }
      finally {
        $relay->disarm();
      }
    });

    $this->applyStreamHeaders($response);
    return $response;
  }

  /**
   * POST /atelier/chat/interrupt/{uuid} — answer a paused HITL turn.
   *
   * Body: {"response": <choice>, "thread_id": <thread>}. Streams the resumed
   * flow's continuation (a further interrupt, or the final result) as SSE.
   */
  public function resolveInterrupt(string $uuid, Request $request): StreamedResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $answer = $payload['response'] ?? NULL;
    $threadId = (string) ($payload['thread_id'] ?? '');
    $turn = $this->turnRequest($payload, $threadId, card: $uuid);

    $processor = $this->processor;
    $relay = $this->streamRelay;
    $response = new StreamedResponse(static function () use ($processor, $relay, $uuid, $answer, $threadId, $turn): void {
      ignore_user_abort(TRUE);
      while (ob_get_level() > 0) {
        ob_end_flush();
      }
      if ($answer === NULL || $answer === '' || $answer === []) {
        echo ChatEvent::error('No answer provided.')->toSseFrame();
        echo ChatEvent::done(['thread_id' => $threadId])->toSseFrame();
        flush();
        return;
      }
      // Same side channel as chat(): the resumed workflow's node events
      // stream live while the resolve call blocks.
      $relay->arm(static function (ChatEvent $event): void {
        echo $event->toSseFrame();
        flush();
      });
      try {
        foreach ($processor->resumeInterrupt($uuid, $answer, $threadId, $turn) as $event) {
          echo $event->toSseFrame();
          flush();
        }
      }
      finally {
        $relay->disarm();
      }
    });

    $this->applyStreamHeaders($response);
    return $response;
  }

  /**
   * What the browser asks for, under its number; one from before 0.45.0 sends
   * none and hears what it always heard (until 0.46.0).
   */
  private function turnRequest(array $payload, string $threadId, string $words = '', array $refs = [], ?string $card = NULL): TurnRequest {
    $number = $payload['number'] ?? NULL;
    $numbered = TurnRequest::isNumber($number);
    $instead = $payload['instead_of_card'] ?? NULL;
    return new TurnRequest($numbered ? $number : $this->uuid->generate(), (int) $this->currentUser()->id(), $threadId, $words, $refs, $card, is_string($instead) ? $instead : NULL, $numbered);
  }

  /**
   * GET /atelier/chat/turn/{number} — what became of a message or an answer.
   *
   * {state, number, thread_id?, changed?, step?}: see {@see TurnDoor}. Another
   * account's number reads as unknown.
   */
  public function turn(string $number): JsonResponse {
    return $this->fresh($this->turnDoor->ask((int) $this->currentUser()->id(), $number));
  }

  /**
   * POST /atelier/chat/turn/{number}/stop — end it, or see that it never starts.
   *
   * Body: {"thread_id": …}. Answers as {@see self::turn()}.
   */
  public function stopTurn(string $number, Request $request): JsonResponse {
    return $this->fresh($this->turnDoor->stop((int) $this->currentUser()->id(), $number, $this->threadOf($request)));
  }

  /**
   * POST /atelier/chat/turn/{number}/withdraw — if it never arrived, it never
   * starts. Ends no work. Body and answer as {@see self::stopTurn()}.
   */
  public function withdrawTurn(string $number, Request $request): JsonResponse {
    return $this->fresh($this->turnDoor->withdraw((int) $this->currentUser()->id(), $number, $this->threadOf($request)));
  }

  private function threadOf(Request $request): string {
    $payload = json_decode($request->getContent() ?: '{}', TRUE);
    return mb_substr(is_array($payload) && is_string($payload['thread_id'] ?? NULL) ? $payload['thread_id'] : '', 0, 191);
  }

  private function fresh(array $answer): JsonResponse {
    return new JsonResponse($answer, 200, ['Cache-Control' => 'no-store, private']);
  }

  /**
   * Whether the console should force the first-run onboarding flow.
   *
   * True only on a genuinely unconfigured site: onboarding never completed AND
   * no model bound to the default role. Cheap (one config read) and
   * provider-neutral — it names a role, never a vendor.
   *
   * The second clause is what keeps the console from nagging an operator who
   * configured the site by another route — the models form at
   * `/admin/config/aincient/models`, or `drush aincient:model-*` — without ever
   * opening the wizard. It used to ask `ai.settings:default_providers.chat`,
   * which answered the same question only because the role layer wrote that
   * config; asking the role layer directly drops a dependency on drupal/ai and
   * removes the indirection between the binding and the question about it.
   */
  private function needsOnboarding(): bool {
    if ((bool) $this->state->get(self::ONBOARDING_COMPLETED, FALSE)) {
      return FALSE;
    }
    return $this->roleResolver->binding($this->roleResolver->defaultRole()) === NULL;
  }

  /**
   * Apply the Server-Sent Events response headers.
   */
  private function applyStreamHeaders(StreamedResponse $response): void {
    $response->headers->set('Content-Type', 'text/event-stream');
    $response->headers->set('Cache-Control', 'no-cache, must-revalidate');
    $response->headers->set('X-Accel-Buffering', 'no');
    $response->headers->set('Connection', 'keep-alive');
  }

  /**
   * GET /atelier/chat/threads — the current user's conversations (newest first).
   *
   * Lightweight list for the console sidebar: one row per thread with a title
   * derived from the first user message and the last-activity timestamp. Message
   * bodies are NOT included — the UI lazy-loads a thread's turns via
   * threadEvents() only when the user opens it. Threads are FlowDrop sessions
   * (single lane); see {@see SessionThreadStore}.
   */
  public function threads(): JsonResponse {
    $threads = $this->threadStore->listThreads((int) $this->currentUser()->id());
    return new JsonResponse(['threads' => $threads]);
  }

  /**
   * GET /atelier/chat/thread/{thread_id}/events — persisted turns for a thread.
   *
   * Returns the thread's turns read from its FlowDrop session, scoped to the
   * current user so a thread id can't be used to read another account's
   * conversation. A still-pending interrupt is surfaced so the console can
   * rebuild the choice widget on reload.
   *
   * Windowed: `?limit=N` returns only the NEWEST N turns (the console opens a
   * thread on its tail and lazy-loads history); `?before=<turn id>` anchors
   * the window on the turns OLDER than that id (the next page up when the
   * user scrolls to the top). `has_more` says whether older turns remain.
   * `?whole_with=<widget>` returns the whole thread when it holds that widget:
   * a page nobody saved is built again from all its `page_preview` turns.
   * The slice happens after assembly — query-level windowing is a later
   * optimisation; the win here is payload + DOM, not entity loads.
   */
  public function threadEvents(string $thread_id, Request $request): JsonResponse {
    $uid = (int) $this->currentUser()->id();
    // Before the messages: an answer that arrives in between is asked for again,
    // the other way round it would be missed.
    $turn = $this->turnDoor->running($uid, $thread_id);
    $turns = $this->threadStore->threadTurns($thread_id, $uid);
    if ($turn !== NULL && $turn['state'] === TurnRecords::BROKE_OFF) {
      // The next turn or cron writes it down; until then it is only said.
      if ($turn['changed'] && $turns !== []) {
        $turns[] = ['id' => 'broke-off', 'role' => 'assistant', 'text' => TurnReply::BROKE_OFF, 'status' => 'failed', 'created' => end($turns)['created']];
      }
      $turn = NULL;
    }

    $before = (string) $request->query->get('before', '');
    if ($before !== '') {
      foreach ($turns as $i => $row) {
        if ((string) $row['id'] === $before) {
          $turns = array_slice($turns, 0, $i);
          break;
        }
      }
    }

    $limit = (int) $request->query->get('limit', 0);
    $hasMore = FALSE;
    $widget = (string) $request->query->get('whole_with', '');
    $whole = $widget !== '' && array_any($turns, static fn (array $turn): bool => in_array($widget, array_column($turn['widgets'] ?? [], 'widget'), TRUE));
    if ($limit > 0 && !$whole && count($turns) > $limit) {
      $hasMore = TRUE;
      $turns = array_slice($turns, -$limit);
    }

    return new JsonResponse([
      'thread_id' => $thread_id,
      'turns' => array_values($turns),
      'has_more' => $hasMore,
      'turn' => $turn,
    ]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/stop — end the running turn.
   *
   * It ends at its next step and says itself, in its own stream, what it did
   * until then. `stopping` is FALSE when no turn is running (any more, or yet).
   * Scoped to the current user.
   */
  public function stopThread(string $thread_id): JsonResponse {
    return new JsonResponse(['thread_id' => $thread_id, 'stopping' => $this->turnDoor->stopThread((int) $this->currentUser()->id(), $thread_id)]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/archive — (un)archive a thread.
   *
   * Body: {"archived": true|false} (defaults to true). Flips the flag on every
   * turn of the thread, scoped to the current user.
   */
  public function archiveThread(string $thread_id, Request $request): JsonResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $archived = (bool) ($payload['archived'] ?? TRUE);

    $touched = $this->threadStore->archive($thread_id, (int) $this->currentUser()->id(), $archived);

    return new JsonResponse(['thread_id' => $thread_id, 'archived' => $archived, 'sessions' => $touched]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/lock — (un)lock (wrap up) a thread.
   *
   * Body: {"locked": true|false (default true), "page_url"?, "page_node"?}.
   * Locking wraps the thread read-only (still listed) and remembers the
   * published page for the celebration pane; unlocking reopens it. This is the
   * milestone (publish) face of the one seal primitive — {@see clearThread} is
   * the plain-clear face. Returns the thread's resource homing so a fresh thread
   * on the same resource re-homes to it. Scoped to the current user.
   */
  public function lockThread(string $thread_id, Request $request): JsonResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $locked = (bool) ($payload['locked'] ?? TRUE);
    $uid = (int) $this->currentUser()->id();

    $published = NULL;
    if ($locked) {
      $ref = array_filter([
        'url' => trim((string) ($payload['page_url'] ?? '')),
        'node' => trim((string) ($payload['page_node'] ?? '')),
      ], static fn(string $v): bool => $v !== '');
      $published = $ref !== [] ? $ref : NULL;
    }

    $touched = $this->threadStore->lock($thread_id, $uid, $locked, $published);

    return new JsonResponse([
      'thread_id' => $thread_id,
      'locked' => $locked,
      'sessions' => $touched,
      'workingNode' => $this->threadStore->workingNode($thread_id, $uid),
    ]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/home — tie a thread to its page or block.
   *
   * Body: {"nid": 12, "langcode"?: "de", "doc"?: "block"}. A block's number is
   * its media id. Sent when the page or block composed in the
   * thread is saved for the first time. A thread that has one keeps it.
   * Scoped to the current user, and to what they may edit: the thread list
   * shows its title.
   */
  public function homeThread(string $thread_id, Request $request): JsonResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $uid = (int) $this->currentUser()->id();
    $nid = is_numeric($payload['nid'] ?? NULL) ? (int) $payload['nid'] : 0;
    $doc = ($payload['doc'] ?? NULL) === 'block' ? 'block' : 'page';
    [$type, $bundle] = $doc === 'block' ? ['media', 'block'] : ['node', 'aincient_page'];
    $saved = $nid > 0 && $this->entityTypeManager()->hasDefinition($type) ? $this->entityTypeManager()->getStorage($type)->load($nid) : NULL;
    if ($saved === NULL || $saved->bundle() !== $bundle || !$saved->access('update')) {
      return new JsonResponse(['error' => 'No such page or block.'], 404);
    }
    $langcode = is_string($payload['langcode'] ?? NULL) ? trim($payload['langcode']) : '';
    $this->threadStore->setWorkingNode($thread_id, $uid, $nid, $langcode, $doc);
    return new JsonResponse(['thread_id' => $thread_id, 'workingNode' => $this->threadStore->workingNode($thread_id, $uid)]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/clear — seal for a fresh start.
   *
   * The plain-clear face of the one seal primitive (studio-navigation.md §4):
   * it wraps the current thread read-only (no publish milestone) and returns the
   * resource it was homed to, so the console can open a fresh buffer on the same
   * Node(nid, lang) — "seal current thread + open fresh buffer on same
   * resource." The actual fresh thread id is minted client-side; the server just
   * seals and hands back the homing. Scoped to the current user.
   */
  public function clearThread(string $thread_id): JsonResponse {
    $uid = (int) $this->currentUser()->id();
    // Sealing also frees the thread's replayed conversation buffer (see
    // SessionThreadStore::lock), so a fresh thread on the same resource can never
    // inherit a stale, discarded anchor from the sealed one.
    $touched = $this->threadStore->lock($thread_id, $uid, TRUE);

    return new JsonResponse([
      'thread_id' => $thread_id,
      'sealed' => (bool) $touched,
      'memoryCleared' => (bool) $touched,
      'workingNode' => $this->threadStore->workingNode($thread_id, $uid),
    ]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/reset — clear the agent memory only.
   *
   * The explicit "reset this chat" primitive: it empties the orchestrator's
   * replayed conversation buffer so the next turn forgets a discarded proposal,
   * WITHOUT sealing the thread or touching its transcript / room homing. The
   * structured backend counterpart to abandoning a draft client-side — a reset
   * path (Brand Discard) can now wipe the live thread's memory directly instead
   * of relying on minting a fresh thread as an implicit clear (DECISIONS 0234).
   * Scoped to the current user.
   */
  public function resetThread(string $thread_id): JsonResponse {
    $cleared = $this->threadStore->clearMemory($thread_id, (int) $this->currentUser()->id());

    return new JsonResponse(['thread_id' => $thread_id, 'memoryCleared' => $cleared]);
  }

  /**
   * POST /atelier/chat/thread/{thread_id}/deleted — it is deleted, or not after all.
   *
   * Body: {"deleted": true|false, "number": "<uuid>"}, one number for each
   * deletion. The thread leaves the list at once and is kept until
   * {@see deleteThread()}, or cron, deletes it for good.
   */
  public function noteThreadDeleted(string $thread_id, Request $request): JsonResponse {
    $payload = json_decode($request->getContent() ?: '{}', TRUE) ?: [];
    $number = $payload['number'] ?? NULL;
    if (!is_string($number) || !Uuid::isValid($number) || !is_bool($payload['deleted'] ?? NULL)) {
      return new JsonResponse(['error' => 'Which deletion is meant is missing.'], 400);
    }
    $touched = $this->threadStore->noteDeleted($thread_id, (int) $this->currentUser()->id(), $number, $payload['deleted']);
    if ($touched === 0 && !$payload['deleted']) {
      return new JsonResponse(['error' => 'The conversation is no longer there.'], 410);
    }
    return new JsonResponse(['thread_id' => $thread_id, 'deleted' => $payload['deleted'], 'sessions' => $touched]);
  }

  /**
   * DELETE /atelier/chat/thread/{thread_id} — delete a thread's session.
   *
   * With `?deletion=<number>` only while that deletion still stands: somebody who
   * went on in the conversation meanwhile keeps it, and their answer runs on.
   */
  public function deleteThread(string $thread_id, Request $request): JsonResponse {
    $uid = (int) $this->currentUser()->id();
    $number = (string) $request->query->get('deletion', '');
    $stands = fn(): bool => $number === '' || $this->threadStore->deletion($thread_id, $uid) === $number;
    $deleted = $this->turnDoor->alone($uid, $thread_id, fn(): int => $stands() ? $this->threadStore->delete($thread_id, $uid) : 0);
    // Whoever hears "still working" stops that work: only when it is to go.
    if ($deleted === NULL && !$stands()) {
      $deleted = 0;
    }
    if ($deleted === NULL) {
      return new JsonResponse(['error' => 'The assistant is still working in this conversation. Stop it first.'], 409);
    }

    return new JsonResponse(['thread_id' => $thread_id, 'deleted' => $deleted]);
  }

}
