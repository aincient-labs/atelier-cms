<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\Component\Utility\Bytes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A picture of 20 MB can be uploaded: the field and the server both let it in.
 *
 * @group aincient_core
 */
final class UploadLimitTest extends TestCase {

  public function testTheFieldAndTheServerAgree(): void {
    $root = dirname(__DIR__, 7);
    $field = Yaml::parseFile("$root/config/sync/field.field.media.image.field_media_image.yml")['settings']['max_filesize'];
    $this->assertGreaterThanOrEqual(20 * 1024 * 1024, Bytes::toNumber($field));
    if (!is_file("$root/docker/Dockerfile")) {
      $this->markTestSkipped('No image is built from here.');
    }
    preg_match('/upload_max_filesize = (\w+)\\\\npost_max_size = (\w+)\\\\n/', (string) file_get_contents("$root/docker/Dockerfile"), $server);
    $this->assertNotSame([], $server, 'The image sets the limits of PHP.');
    $this->assertGreaterThanOrEqual(Bytes::toNumber($field), Bytes::toNumber($server[1]));
    $this->assertGreaterThan(Bytes::toNumber($server[1]), Bytes::toNumber($server[2]), 'The request is larger than the file.');
  }

}
