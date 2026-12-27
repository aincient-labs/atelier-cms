<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\Hook\DatabaseRequirement;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\MissingDependencyException;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Atelier installs on PostgreSQL only.
 */
#[Group('aincient_core')]
final class DatabaseRequirementTest extends UnitTestCase {

  private function on(string $type): DatabaseRequirement {
    \Drupal::setContainer($this->createContainer());
    $database = $this->createMock(Connection::class);
    $database->method('databaseType')->willReturn($type);
    return new DatabaseRequirement($database);
  }

  private function createContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    return $container;
  }

  public function testPostgresIsFine(): void {
    $hook = $this->on('pgsql');
    $this->assertSame([], $hook->runtimeRequirements());
    $hook->modulePreinstall('aincient_core');
  }

  public function testAnotherDatabaseIsRefused(): void {
    $hook = $this->on('sqlite');
    $this->assertSame(RequirementSeverity::Error, $hook->runtimeRequirements()['aincient_core_database']['severity']);
    // Only our own install is refused.
    $hook->modulePreinstall('views');
    $this->expectException(MissingDependencyException::class);
    $this->expectExceptionMessage('Atelier needs PostgreSQL. This site runs on sqlite.');
    $hook->modulePreinstall('aincient_core');
  }

}
