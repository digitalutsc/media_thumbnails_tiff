<?php

namespace Drupal\Tests\media_thumbnails_tiff\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\media\MediaTypeInterface;
use Drupal\media_thumbnails_tiff\Plugin\MediaThumbnail\MediaThumbnailTiff;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the TIFF thumbnail plugin definition, requirements and uninstall.
 *
 * @group media_thumbnails_tiff
 */
#[RunTestsInSeparateProcesses]
class MediaThumbnailTiffPluginTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'media_thumbnails_tiff',
    'media_thumbnails',
    'media',
    'file',
    'image',
    'field',
    'user',
    'system',
    'dblog',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig([
      'field',
      'system',
      'image',
      'file',
      'media',
      'media_thumbnails',
    ]);
  }

  /**
   * Tests that the plugin is discovered with its label and MIME type.
   */
  public function testPluginDefinition() {
    $manager = $this->container->get('plugin.manager.media_thumbnail');
    $definition = $manager->getDefinition('media_thumbnail_tiff');
    $this->assertSame(MediaThumbnailTiff::class, $definition['class']);
    $this->assertSame('media_thumbnails_tiff', $definition['provider']);
    $this->assertSame('Media Thumbnail Tiff', (string) $definition['label']);
    $this->assertSame(['image/tiff'], $definition['mime']);
  }

  /**
   * Tests that the plugin handles TIFF media and nothing else.
   */
  public function testPluginSelectedByMimeType() {
    $type = $this->createMediaType('file');
    $manager = $this->container->get('plugin.manager.media_thumbnail');

    $tiff = $this->createMedia($type, 'scan.tif', 'image/tiff');
    $this->assertSame('media_thumbnail_tiff', $manager->getPluginId($tiff));
    $this->assertTrue($manager->hasPlugin($tiff));

    $others = [
      'scan.jp2' => 'image/jp2',
      'photo.jpg' => 'image/jpeg',
      'report.pdf' => 'application/pdf',
    ];
    foreach ($others as $filename => $mime) {
      $media = $this->createMedia($type, $filename, $mime);
      $this->assertNull($manager->getPluginId($media), $mime);
      $this->assertFalse($manager->hasPlugin($media), $mime);
    }

    // A media item without a file has no plugin.
    $empty = Media::create(['bundle' => $type->id(), 'name' => 'Empty']);
    $this->assertNull($manager->getPluginId($empty));
  }

  /**
   * Tests the plugin without the Imagick extension: no thumbnail, a warning.
   */
  public function testWithoutImagick() {
    if (extension_loaded('imagick')) {
      $this->markTestSkipped('The Imagick extension is loaded.');
    }
    file_put_contents('public://scan.tif', 'II*');
    $plugin = $this->container->get('plugin.manager.media_thumbnail')
      ->createInstance('media_thumbnail_tiff', ['width' => 500]);

    $this->assertNull($plugin->createThumbnail('public://scan.tif'));
    $messages = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message'])
      ->condition('type', 'media thumbnails')
      ->execute()
      ->fetchCol();
    $this->assertContains('Imagick php extension not loaded.', $messages);
  }

  /**
   * Tests hook_requirements(): an error without Imagick, OK with it.
   */
  public function testRequirements() {
    require_once $this->root . '/core/includes/install.inc';
    $this->container->get('module_handler')
      ->loadInclude('media_thumbnails_tiff', 'install');

    foreach (['install', 'runtime'] as $phase) {
      $requirements = media_thumbnails_tiff_requirements($phase);
      $this->assertSame(['imagick'], array_keys($requirements));
      $requirement = $requirements['imagick'];
      $this->assertSame('ImageMagick', (string) $requirement['title']);
      if (extension_loaded('imagick')) {
        $this->assertSame('Enabled', (string) $requirement['value']);
        $this->assertArrayNotHasKey('severity', $requirement);
      }
      else {
        $this->assertSame('Not found', (string) $requirement['value']);
        $this->assertSame(REQUIREMENT_ERROR, $requirement['severity']);
        $this->assertStringContainsString('ImageMagick PHP extension', (string) $requirement['description']);
      }
    }
  }

  /**
   * Tests that uninstalling removes the plugin and reinstalling restores it.
   */
  public function testUninstallAndReinstall() {
    $installer = $this->container->get('module_installer');

    $installer->uninstall(['media_thumbnails_tiff']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('media_thumbnails_tiff'));
    $this->assertFalse($this->container->get('plugin.manager.media_thumbnail')->hasDefinition('media_thumbnail_tiff'));
    $this->assertTrue($this->container->get('module_handler')->moduleExists('media_thumbnails'));

    $installer->install(['media_thumbnails_tiff']);
    $this->assertTrue($this->container->get('plugin.manager.media_thumbnail')->hasDefinition('media_thumbnail_tiff'));
  }

  /**
   * Creates an unsaved media item whose source is a new file entity.
   *
   * @param \Drupal\media\MediaTypeInterface $type
   *   The media type.
   * @param string $filename
   *   The file name.
   * @param string $mime
   *   The file's MIME type.
   *
   * @return \Drupal\media\MediaInterface
   *   The media item.
   */
  protected function createMedia(MediaTypeInterface $type, string $filename, string $mime): MediaInterface {
    $file = File::create([
      'uri' => 'public://' . $filename,
      'filename' => $filename,
      'filemime' => $mime,
    ]);
    $file->save();
    $source_field = $type->getSource()->getConfiguration()['source_field'];
    return Media::create([
      'bundle' => $type->id(),
      'name' => $filename,
      $source_field => $file->id(),
    ]);
  }

}
