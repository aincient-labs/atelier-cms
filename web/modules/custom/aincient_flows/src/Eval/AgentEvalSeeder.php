<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;

/**
 * Seeds the library images and pages a case names, and removes everything a
 * run left behind. Every seeded name starts with "Eval".
 */
final class AgentEvalSeeder {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * @param array<string, mixed> $seed
   *   `{media: [{name, alt}], pages: [{title, published?, alias?}]}`.
   */
  public function seed(array $seed, AgentEvalContext $ctx): void {
    $source = DRUPAL_ROOT . '/core/misc/druplicon.png';
    foreach ((array) ($seed['media'] ?? []) as $item) {
      $name = (string) $item['name'];
      $this->mustBeEval($name);
      $target = 'public://eval-' . substr(md5($name), 0, 8) . '.png';
      $uri = $this->fileSystem->copy($source, $target, FileExists::Replace);
      $file = $this->entityTypeManager->getStorage('file')->create(['uri' => $uri, 'status' => 1]);
      $file->save();
      $ctx->seeded['files'][] = (int) $file->id();
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => 'image',
        'name' => $name,
        'status' => 1,
        'field_media_image' => ['target_id' => $file->id(), 'alt' => (string) ($item['alt'] ?? '')],
      ]);
      $media->save();
      $ctx->seeded['media'][] = (int) $media->id();
      $ctx->tokens['media:' . $name] = 'media:' . $media->id();
    }
    foreach ((array) ($seed['pages'] ?? []) as $item) {
      $title = (string) $item['title'];
      $this->mustBeEval($title);
      $values = [
        'type' => 'aincient_page',
        'title' => $title,
        'status' => ($item['published'] ?? TRUE) ? 1 : 0,
      ];
      if (isset($item['alias'])) {
        $values['path'] = ['alias' => (string) $item['alias'], 'pathauto' => 0];
      }
      $node = $this->entityTypeManager->getStorage('node')->create($values);
      $node->save();
      $ctx->seeded['pages'][] = (int) $node->id();
      $ctx->tokens['page:' . $title] = 'entity:node:' . $node->id();
    }
  }

  /**
   * Media created since a mark (the highest media id before the turn).
   *
   * @return list<array{id: int, name: string, alt: string}>
   */
  public function newMedia(int $mark, AgentEvalContext $ctx): array {
    $storage = $this->entityTypeManager->getStorage('media');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('mid', $mark, '>')->sort('mid')->execute();
    $out = [];
    foreach ($storage->loadMultiple($ids) as $media) {
      $id = (int) $media->id();
      if (in_array($id, $ctx->seeded['media'], TRUE) || in_array($id, $ctx->createdMedia, TRUE)) {
        continue;
      }
      $ctx->createdMedia[] = $id;
      $alt = '';
      try {
        $field = $media->getSource()->getConfiguration()['source_field'] ?? 'field_media_image';
        $alt = (string) ($media->get($field)->alt ?? '');
      }
      catch (\Throwable) {
      }
      $out[] = ['id' => $id, 'name' => (string) $media->label(), 'alt' => $alt];
    }
    return $out;
  }

  public function maxMediaId(): int {
    $ids = $this->entityTypeManager->getStorage('media')->getQuery()->accessCheck(FALSE)->sort('mid', 'DESC')->range(0, 1)->execute();
    return $ids === [] ? 0 : (int) max($ids);
  }

  /**
   * Whether each token names something that exists.
   *
   * @param list<string> $tokens
   *
   * @return array<string, bool>
   */
  public function known(array $tokens): array {
    $out = [];
    foreach ($tokens as $token) {
      [$type, $id] = str_starts_with($token, 'media:') ? ['media', (int) substr($token, 6)] : ['node', (int) substr($token, 12)];
      $out[$token] = $this->entityTypeManager->getStorage($type)->load($id) !== NULL;
    }
    return $out;
  }

  public function cleanUp(AgentEvalContext $ctx): void {
    $media = array_merge($ctx->seeded['media'], $ctx->createdMedia);
    $storage = $this->entityTypeManager->getStorage('media');
    $files = $ctx->seeded['files'];
    foreach ($storage->loadMultiple($media) as $item) {
      foreach ($item->getSource()->getConfiguration() as $k => $field) {
        if ($k === 'source_field' && is_string($field) && $item->hasField($field)) {
          foreach ($item->get($field)->getValue() as $row) {
            if (!empty($row['target_id'])) {
              $files[] = (int) $row['target_id'];
            }
          }
        }
      }
    }
    $storage->delete($storage->loadMultiple($media));
    $nodes = $this->entityTypeManager->getStorage('node');
    $nodes->delete($nodes->loadMultiple(array_merge($ctx->seeded['pages'], $ctx->savedPages)));
    $fileStorage = $this->entityTypeManager->getStorage('file');
    $fileStorage->delete($fileStorage->loadMultiple(array_unique($files)));
  }

  private function mustBeEval(string $name): void {
    if (!str_starts_with($name, 'Eval')) {
      throw new \InvalidArgumentException("Seeded name \"$name\" must start with \"Eval\" so it is never mistaken for site content.");
    }
  }

}
