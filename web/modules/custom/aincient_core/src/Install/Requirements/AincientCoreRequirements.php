<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Install\Requirements;

use Drupal\Core\Database\Database;
use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Atelier installs on PostgreSQL only (umbrella DECISIONS 0179, 0646).
 *
 * The code uses its row locks and full-text search without a fallback.
 */
final class AincientCoreRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    return self::database(Database::getConnection()->databaseType());
  }

  /**
   * The requirement a site on this type of database does not meet, if any.
   *
   * @return array<string, array<string, mixed>>
   *   Keyed as core expects; empty on PostgreSQL.
   */
  public static function database(string $type): array {
    return $type === 'pgsql' ? [] : [
      'aincient_core_database' => [
        'title' => new TranslatableMarkup('Atelier database'),
        'value' => $type,
        'description' => new TranslatableMarkup('Atelier needs PostgreSQL. This site runs on @type.', ['@type' => $type]),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
