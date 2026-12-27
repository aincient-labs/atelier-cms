<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Theme;

use Drupal\Core\Asset\LibrariesDirectoryFileFinder;
use Drupal\Core\Asset\LibraryDependencyResolver;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Asset\LibraryDiscoveryParser;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

/**
 * Core's library parser for the styles and scripts of one component.
 *
 * Core reads those of all components together, for every page; one it cannot
 * read stops them all.
 */
final class ComponentLibraryTrial extends LibraryDiscoveryParser {

  private array $library = [];

  /**
   * Takes only what the parser needs for one library; no parent call, as the
   * parent wants the component manager this is made for.
   */
  public function __construct(
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected LibrariesDirectoryFileFinder $librariesDirectoryFileFinder,
  ) {}

  /**
   * Throws what core would throw.
   */
  public function read(string $id, array $library): void {
    $this->library = [$id => $library];
    $read = $this->buildByExtension('core')[$id];
    // The keys core acts on for libraries of themes and of its own; for a
    // component they end in an error, some only under one theme.
    if (($read['override'] ?? FALSE) !== FALSE) {
      throw new \InvalidArgumentException('"override" cannot be used in libraryOverrides');
    }
    if (array_filter(is_array($read['moved_files'] ?? NULL) ? $read['moved_files'] : [], static fn ($moved): bool => !is_array($moved)) !== []) {
      throw new \InvalidArgumentException('"moved_files" cannot be used in libraryOverrides');
    }
    if (is_array($read['deprecated'] ?? NULL)) {
      throw new \InvalidArgumentException('"deprecated" must be a text');
    }
    foreach (['js', 'css'] as $type) {
      foreach ($read[$type] as $file) {
        if (!empty($file['attributes']) && !is_array($file['attributes'])) {
          throw new \InvalidArgumentException('"attributes" of a file must be a mapping');
        }
        if (!in_array($file['type'], ['file', 'external'], TRUE)) {
          throw new \InvalidArgumentException('"type" of a file is "file" or "external"; for a module write attributes: { type: module }');
        }
      }
    }
    // What a page that shows the component does with its dependencies.
    (new LibraryDependencyResolver(self::only($id, $read)))->getLibrariesWithDependencies(["core/$id"]);
  }

  /**
   * Knows this library and no other.
   */
  private static function only(string $id, array $library): LibraryDiscoveryInterface {
    return new class ($id, $library) implements LibraryDiscoveryInterface {

      public function __construct(private readonly string $id, private readonly array $library) {}

      /**
       * {@inheritdoc}
       */
      public function getLibrariesByExtension($extension): array {
        return $extension === 'core' ? [$this->id => $this->library] : [];
      }

      /**
       * {@inheritdoc}
       */
      public function getLibraryByName($extension, $name): array|false {
        return $extension === 'core' && $name === $this->id ? $this->library : FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function clearCachedDefinitions(): void {}

    };
  }

  /**
   * {@inheritdoc}
   */
  protected function parseLibraryInfo($extension, $path): array {
    return $this->library;
  }

  /**
   * {@inheritdoc}
   */
  protected function applyLibrariesOverride($libraries, $extension): array {
    return $libraries;
  }

}
