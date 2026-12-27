<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

/**
 * What one case run created, so `finally` can remove all of it.
 */
final class AgentEvalContext {

  /** @var array{media: list<int>, files: list<int>, pages: list<int>} */
  public array $seeded = ['media' => [], 'files' => [], 'pages' => []];

  /** @var array<string, string> "media:Name" / "page:Title" => token. */
  public array $tokens = [];

  /** Media the agent made during the run (deleted after grading). @var list<int> */
  public array $createdMedia = [];

  /** How many of those newMedia() has told. */
  public int $toldMedia = 0;

  /** Pages the harness saved (a fixture page, or a built draft for Checks). @var list<int> */
  public array $savedPages = [];

  /** The saved fixture page the studio would have open, if any. */
  public ?int $workingNid = NULL;

}
