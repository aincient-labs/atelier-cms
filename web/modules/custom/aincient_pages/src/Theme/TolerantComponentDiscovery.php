<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Theme;

use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Plugin\Discovery\DirectoryWithMetadataDiscovery;
use Drupal\Core\Plugin\Discovery\DirectoryWithMetadataPluginDiscovery;

/**
 * Finds components, and leaves out what cannot be read: core stops at the first
 * one, and with it every page.
 */
final class TolerantComponentDiscovery extends DirectoryWithMetadataPluginDiscovery {

  /**
   * @param array<string, string> $directories
   *   Provider => directory.
   * @param \Closure(string, string): void $leftOut
   *   Told the component's id and why it is left out.
   */
  public function __construct(array $directories, \Closure $leftOut) {
    $this->discovery = new class ($directories, 'component', $leftOut) extends DirectoryWithMetadataDiscovery {

      public function __construct(array $directories, string $suffix, private readonly \Closure $leftOut) {
        parent::__construct($directories, $suffix);
      }

      /**
       * {@inheritdoc}
       */
      protected function findFiles(): array {
        $files = parent::findFiles();
        foreach ($files as $file => $provider) {
          $id = $this->getIdentifier($file, []);
          $why = self::fault($file, $id, $provider);
          if ($why !== NULL) {
            ($this->leftOut)($id, 'Its file ' . basename($file) . ' cannot be used: ' . $why);
            unset($files[$file]);
          }
        }
        return $files;
      }

      private static function fault(string $file, string $id, string $provider): ?string {
        $text = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
        if ($text === FALSE) {
          return 'the site may not read it';
        }
        try {
          $data = Yaml::decode($text) ?: [];
        }
        catch (InvalidDataTypeException $e) {
          return $e->getMessage();
        }
        if (!is_array($data)) {
          return 'it holds only text';
        }
        // Core believes the file, and then does not find the component.
        if (($data['id'] ?? $id) !== $id || ($data['provider'] ?? $provider) !== $provider) {
          return 'it sets an id or provider of its own';
        }
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      protected function getDirectoryIterator($directory): \RecursiveIteratorIterator {
        $closed = function (string $path): void {
          ($this->leftOut)($this->getIdentifier($path . '/' . basename($path), []), 'The site may not open the folder ' . basename($path) . '.');
        };
        try {
          $files = parent::getDirectoryIterator($directory)->getInnerIterator();
        }
        catch (\UnexpectedValueException) {
          $closed($directory);
          $files = new \RecursiveArrayIterator([]);
        }
        return new class ($files, $closed) extends \RecursiveIteratorIterator {

          public function __construct(\RecursiveIterator $files, private readonly \Closure $closed) {
            parent::__construct($files);
          }

          public function callGetChildren(): \RecursiveIterator {
            try {
              return parent::callGetChildren();
            }
            catch (\UnexpectedValueException) {
              ($this->closed)($this->current()->getPathname());
              return new \RecursiveArrayIterator([]);
            }
          }

        };
      }

    };
  }

}
