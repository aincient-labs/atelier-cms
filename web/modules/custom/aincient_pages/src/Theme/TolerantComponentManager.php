<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Theme;

use Drupal\Core\Plugin\Discovery\DirectoryWithMetadataPluginDiscovery;
use Drupal\Core\Theme\ComponentPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Core's component manager, except that a faulty component costs only itself.
 *
 * Packs come from others. In core one component file with a mistake, or one
 * replacement that does not fit, throws from every call, so every page and the
 * console answer 500. Here it is left out, logged, and named on the status
 * report and by atelier:pack-validate. A section that used it stays stored
 * (0645) and comes back with the repaired file.
 */
final class TolerantComponentManager extends ComponentPluginManager {

  /**
   * Beside core's own entry, written with it.
   */
  private const LEFT_OUT = 'component_plugins:left_out';

  /**
   * Component id => why it is left out.
   *
   * @var array<string, string>
   */
  private array $leftOut = [];

  private ?LoggerInterface $logger = NULL;

  private ?ComponentLibraryTrial $libraryTrial = NULL;

  public function setLibraryTrial(ComponentLibraryTrial $trial): void {
    $this->libraryTrial = $trial;
  }

  public function setLogger(LoggerInterface $logger): void {
    $this->logger = $logger;
  }

  /**
   * The components that are left out, each with the reason.
   *
   * @return array<string, string>
   */
  public function leftOut(): array {
    $this->getDefinitions();
    $known = $this->cacheBackend->get(self::LEFT_OUT);
    if (!$known) {
      $this->clearCachedDefinitions();
      $this->getDefinitions();
      return $this->leftOut;
    }
    return $known->data;
  }

  /**
   * {@inheritdoc}
   */
  protected function findDefinitions(): array {
    $this->leftOut = [];
    $definitions = parent::findDefinitions();
    foreach ($this->leftOut as $id => $why) {
      $this->logger?->error('The component @id is left out. @why', ['@id' => $id, '@why' => $why]);
    }
    $this->cacheBackend->set(self::LEFT_OUT, $this->leftOut);
    return $definitions;
  }

  /**
   * {@inheritdoc}
   */
  protected function getDiscovery(): DirectoryWithMetadataPluginDiscovery {
    if (!isset($this->discovery)) {
      $directories = array_map(
        static fn(string $path): string => rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'components',
        [...$this->moduleHandler->getModuleDirectories(), ...$this->themeHandler->getThemeDirectories()],
      );
      $this->discovery = new TolerantComponentDiscovery($directories, function (string $id, string $why): void {
        $this->leftOut[$id] = $why;
      });
    }
    return $this->discovery;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterDefinitions(&$definitions): void {
    $definitions = array_filter($definitions);
    foreach ($definitions as $id => $definition) {
      try {
        $this->tryOut($id, $definition);
      }
      catch (\Throwable $e) {
        $this->leftOut[$id] = 'It cannot be used: ' . $e->getMessage();
        unset($definitions[$id]);
      }
    }
    foreach ($definitions as $id => $definition) {
      $replaces = $definition['replaces'] ?? NULL;
      $original = $replaces ? $definitions[$replaces] ?? NULL : NULL;
      if ($original === NULL) {
        continue;
      }
      try {
        if (empty($original['props']) || empty($definition['props'])) {
          throw new \InvalidArgumentException('both need to describe their fields');
        }
        $this->compatibilityChecker->isCompatible($original['props'], $definition['props']);
      }
      catch (\Throwable $e) {
        $this->leftOut[$id] = sprintf('It cannot replace %s, which is shown instead: %s', $replaces, $e->getMessage());
        unset($definitions[$id]);
      }
    }
    parent::alterDefinitions($definitions);
  }

  /**
   * {@inheritdoc}
   */
  public function processDefinition(&$definition, $plugin_id): void {
    try {
      parent::processDefinition($definition, $plugin_id);
    }
    catch (\Throwable $e) {
      $this->leftOut[$plugin_id] = 'It cannot be used: ' . $e->getMessage();
      // Goes in alterDefinitions().
      $definition = [];
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function libraryFromDefinition(array $definition): array {
    $library = parent::libraryFromDefinition($definition);
    // `license: MIT` is what people write; core wants the parts, and only
    // fails when it joins the files.
    if (is_scalar($library['license'] ?? NULL)) {
      $library['license'] = ['name' => (string) $library['license'], 'url' => ''];
    }
    return $library;
  }

  /**
   * Makes the component the way core will for every page. Throws when it can't,
   * and only then: what a live site shows today, it goes on showing.
   */
  private function tryOut(string $id, array $definition): void {
    if (is_array($definition['replaces'] ?? NULL)) {
      throw new \InvalidArgumentException('"replaces" takes the name of one component');
    }
    $this->definitions = [$id => $this->alterDefinition($definition)];
    try {
      $component = $this->createInstance($id);
      if ($component->library) {
        $this->libraryTrial?->read('components.' . str_replace(':', '--', $id), $component->library);
      }
      // Core's own check, which runs with PHP's assertions only.
      assert($this->componentValidator->validateDefinition($this->definitions[$id], $component->metadata->mandatorySchemas));
    }
    finally {
      $this->definitions = NULL;
    }
  }

}
