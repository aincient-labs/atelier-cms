<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Plugin\AiCapability;

use Drupal\aincient_pages\PageModerationState;
use Drupal\aincient_pages\SiteStructure;
use Drupal\aincient_pages\Reference\ReferenceCatalog;
use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AIncient capability: find REAL content to reference in a page.
 *
 * The page agent's one bridge to existing entities. The page schema stores every
 * reference as a text TOKEN (resolved at render by
 * {@see \Drupal\aincient_pages\EntityEmbedResolver}); this tool searches the
 * unified reference catalog ({@see ReferenceCatalog} — the SAME surface the studio
 * picker shows) and returns those tokens so the agent can drop a real image,
 * embed an existing page, or place a global block instead of inventing an id:
 *
 *   find_reference "team" types="media"  →  media:42 — "Team photo" …
 *   find_reference "pricing" types="node" →  entity:node:15 — "Pricing" …
 *
 * Read-only: it finds, it never creates (humans upload images / author blocks in
 * the studio). Returns plain text the agent reads — not a widget.
 */
#[Capability(
  id: 'aincient_pages:find_reference',
  function_name: 'aincient_find_reference',
  name: 'Find reference',
  description: 'Find REAL existing content to reference in a page, returned as a text TOKEN you put straight into a prop. Use it instead of inventing an id or a URL. Token → where it goes: `media:<id>` in an image / avatar / cover prop; `entity:node:<id>` in a LINK prop (cta_url, secondary_url, a logo row\'s url: it follows the page when it moves) or in an embed section\'s `entity` (append @teaser or @full); `block:<id>` in a block section\'s `ref`; `entity:user:<id>` (only with types "user") in an embed section. Pages come with their address, status and parent; drafts are listed too and are valid link targets (the link stays hidden from visitors until the page is published). Images come with alt text and size. Pass "query" (part of a title, an address like "/team", or an image\'s alt text) and optional "types" (CSV of: page, image, block, user). Lists 10 per type and counts the rest. This is how you answer "what pages can I link to?": search rather than guess. If nothing fits, tell the user to upload the image or author the block in the page studio; never invent a token or a URL.',
  context_definitions: [
    'query' => new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Search'),
      description: new TranslatableMarkup('Optional filter: part of a title, an address ("/team") or an image\'s alt text. Omit to list the most recent.'),
      required: FALSE,
    ),
    'types' => new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Types'),
      description: new TranslatableMarkup('Optional CSV of types: page, image, block, user (node and media also work). Omit for pages, images and blocks.'),
      required: FALSE,
    ),
  ],
)]
final class FindReference extends CapabilityBase implements ExecutableCapabilityInterface {

  /**
   * The unified reference catalog.
   */
  protected ReferenceCatalog $catalog;

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * The per-translation moderation state reader.
   */
  protected PageModerationState $states;

  /**
   * The language manager (current CONTENT language).
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * The site structure (page parents), when the site has one.
   */
  protected ?SiteStructure $structure = NULL;

  /**
   * The entity type manager (a parent page's title).
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The readable output (a token list, or a note that nothing matched).
   */
  protected string $result = '';

  /**
   * Rows listed per type; the rest are counted.
   */
  private const PER_TYPE = 10;

  /**
   * The most rows counted per type ("40+ more" above it).
   */
  private const COUNT_CAP = 50;

  /**
   * Searched when no types are given. People and brand revisions are rarely
   * page content, so they are listed only when asked for by name.
   */
  private const DEFAULT_TYPES = ['node', 'media', 'block'];

  /**
   * The words a model reaches for, mapped to the catalog's type keys.
   */
  private const TYPE_ALIASES = [
    'page' => 'node',
    'pages' => 'node',
    'image' => 'media',
    'images' => 'media',
    'blocks' => 'block',
    'users' => 'user',
    'person' => 'user',
    'people' => 'user',
  ];

  /**
   * One heading per type: where its token goes.
   */
  private const HEADINGS = [
    'node' => 'Pages — put entity:node:<id> in a link prop (cta_url, secondary_url, a logo row\'s url) or an embed section\'s `entity`; a draft is a valid target, its link stays hidden from visitors until the page is published:',
    'media' => 'Images — put media:<id> in an image, avatar or cover prop:',
    'block' => 'Blocks — put block:<id> in a block section\'s `ref`:',
    'user' => 'People — put entity:user:<id> in an embed section\'s `entity`:',
  ];

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->catalog = $container->get('aincient_pages.reference_catalog');
    $instance->currentUser = $container->get('current_user');
    $instance->states = new PageModerationState(
      $container->get('aincient_pages.moderation'),
      $container->get('entity_type.manager'),
    );
    $instance->languageManager = $container->get('language_manager');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->structure = $container->has('aincient_pages.site_structure') ? $container->get('aincient_pages.site_structure') : NULL;
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    // The Media studio picks images, and the Redirects room its target pages:
    // whoever has only those finds only that.
    $only = NULL;
    if (!self::mayUseStudio($this->currentUser, 'content')) {
      $only = array_keys(array_filter([
        'media' => $this->currentUser->hasPermission('use aincient studio media'),
        'node' => $this->currentUser->hasPermission('use aincient studio redirects'),
      ]));
      if ($only === []) {
        $this->result = 'Error: you do not have permission to browse content.';
        return;
      }
    }

    $query = trim((string) ($this->getContextValue('query') ?? ''));
    $typesRaw = trim((string) ($this->getContextValue('types') ?? ''));
    $types = $typesRaw !== ''
      ? array_values(array_intersect(
        array_map(static fn(string $t): string => self::TYPE_ALIASES[$t] ?? $t, array_filter(array_map('trim', explode(',', strtolower($typesRaw))))),
        $this->catalog->types(),
      ))
      : self::DEFAULT_TYPES;
    if ($only !== NULL) {
      $types = array_values(array_intersect($types, $only)) ?: $only;
      $typesRaw = implode(', ', array_map(static fn(string $type): string => $type === 'node' ? 'page' : 'image', $types));
    }
    if ($types === []) {
      $this->result = sprintf('Unknown types "%s". Use any of: %s.', $typesRaw, implode(', ', $this->catalog->types()));
      return;
    }

    $sections = [];
    $found = 0;
    foreach ($types as $type) {
      // One more than a page of rows per batch, so "N more" can be counted up
      // to the cap without listing them.
      $rows = $this->catalog->search([$type], $query !== '' ? $query : NULL, self::COUNT_CAP + 1);
      // A discarded image is unpublished (DECISIONS 0512): the person rejected
      // it, so the agent never offers it again. Draft pages and blocks stay: a
      // draft is a link target (DECISIONS 0563).
      $rows = array_values(array_filter(
        $rows,
        static fn(array $row): bool => !($type === 'media' && ($row['status'] ?? NULL) === 'unpublished'),
      ));
      if ($rows === []) {
        continue;
      }
      $found += count($rows);
      $lines = [self::HEADINGS[$type] ?? sprintf('%s:', ucfirst($type))];
      foreach (array_slice($rows, 0, self::PER_TYPE) as $row) {
        $lines[] = $this->line($row);
      }
      $rest = count($rows) - self::PER_TYPE;
      if ($rest > 0) {
        $lines[] = sprintf(
          '  … and %s more — pass a "query" to narrow.',
          count($rows) > self::COUNT_CAP ? ($rest - 1) . '+' : (string) $rest,
        );
      }
      $sections[] = implode("\n", $lines);
    }

    if ($found === 0) {
      $scope = $typesRaw !== '' ? sprintf(' of type %s', $typesRaw) : '';
      $this->result = $query !== ''
        ? sprintf('No content%s matches "%s". Ask the user to add it in the page studio, then try again — do not invent a token.', $scope, $query)
        : sprintf('No content%s found. Ask the user to add it in the page studio — do not invent a token.', $scope);
      return;
    }
    $this->result = implode("\n\n", $sections);
  }

  /**
   * One readable line for a descriptor, shaped by its type.
   */
  private function line(array $row): string {
    $type = (string) $row['type'];
    $parts = [$row['token'], sprintf('"%s"', $row['label'])];
    if ($type === 'node') {
      $parts[] = (string) ($row['meta']['address'] ?? '') ?: '(no address)';
      $parts[] = $this->pageStatus($row);
      $parent = $this->parentText($row);
      if ($parent !== NULL) {
        $parts[] = $parent;
      }
      if (($row['meta']['bundle'] ?? 'aincient_page') !== 'aincient_page') {
        $parts[] = (string) $row['meta']['bundle'];
      }
    }
    elseif ($type === 'media') {
      $alt = trim((string) ($row['description'] ?? ''));
      $parts[] = $alt !== '' ? sprintf('alt "%s"', $alt) : 'no alt text';
      if (!empty($row['meta']['width'])) {
        $parts[] = sprintf('%d×%d', $row['meta']['width'], $row['meta']['height']);
      }
    }
    else {
      $gloss = trim((string) ($row['description'] ?? ''));
      if ($gloss !== '') {
        $parts[] = $gloss;
      }
      if (($row['status'] ?? NULL) === 'unpublished') {
        $parts[] = 'unpublished';
      }
    }
    return '- ' . implode(' · ', $parts);
  }

  /**
   * "state: Draft · published copy live" for a moderated page, else
   * published / draft.
   */
  private function pageStatus(array $row): string {
    if (($row['meta']['bundle'] ?? '') === 'aincient_page' && preg_match('/^entity:node:(\d+)/', (string) $row['token'], $m)) {
      $langcode = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
      $state = $this->states->describe($m[1], 'aincient_page', $langcode);
      if ($state !== NULL) {
        return 'state: ' . $state['label'] . ($state['live'] ? '' : ' (hidden from visitors until published)');
      }
    }
    return ($row['status'] ?? NULL) === 'unpublished' ? 'draft (hidden from visitors until published)' : 'published';
  }

  /**
   * 'under "Company" (entity:node:3)' for a page placed below another, or NULL.
   */
  private function parentText(array $row): ?string {
    if ($this->structure === NULL || !preg_match('/^entity:node:(\d+)/', (string) $row['token'], $m) || !$this->structure->available()) {
      return NULL;
    }
    $parents = $this->structure->parents((int) $m[1]);
    $parent = $parents === [] ? NULL : $this->entityTypeManager->getStorage('node')->load(end($parents));
    return $parent === NULL ? NULL : sprintf('under "%s" (entity:node:%d)', $parent->label(), $parent->id());
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->result;
  }

}
