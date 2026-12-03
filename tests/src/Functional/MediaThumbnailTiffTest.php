<?php

namespace Drupal\Tests\media_thumbnails_tiff\Functional;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\media\MediaTypeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests thumbnail generation for TIFF media.
 *
 * Thumbnails are made with the Imagick PHP extension. Tests that need it to
 * read and write TIFF are skipped when it is missing (the CI image has no
 * Imagick); the others check that a TIFF media item can always be saved and
 * shown, whatever its file.
 *
 * @group media_thumbnails_tiff
 */
#[RunTestsInSeparateProcesses]
class MediaThumbnailTiffTest extends BrowserTestBase {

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
    'dblog',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The media type used for TIFF files.
   *
   * @var \Drupal\media\MediaTypeInterface
   */
  protected MediaTypeInterface $mediaType;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->mediaType = $this->createMediaType('file', [
      'id' => 'document',
      'label' => 'Document',
    ]);
    $this->mediaType->getSource()
      ->getSourceFieldDefinition($this->mediaType)
      ->setSetting('file_extensions', 'tif tiff')
      ->save();
  }

  /**
   * Tests that a new TIFF media item gets a JPEG thumbnail of its image.
   */
  public function testThumbnailForTiffMedia() {
    $this->requireTiffSupport();
    $file = $this->createTiffFile('scan.tif', 1200, 600, ['red']);
    $media = $this->createMedia($file);

    $thumbnail = $media->get('thumbnail')->entity;
    $this->assertInstanceOf(FileInterface::class, $thumbnail);
    $this->assertSame('public://scan.tif.jpg', $thumbnail->getFileUri());
    $this->assertSame('image/jpeg', $thumbnail->getMimeType());
    $this->assertTrue($thumbnail->isPermanent());
    $this->assertImage($thumbnail, 500, 250, 'red');
  }

  /**
   * Tests that an image narrower than the thumbnail width is not enlarged.
   */
  public function testSmallTiffKeepsItsSize() {
    $this->requireTiffSupport();
    $this->createTiffFile('small.tif', 200, 100, ['blue']);

    $thumbnail = $this->createThumbnail('public://small.tif');
    $this->assertInstanceOf(FileInterface::class, $thumbnail);
    $this->assertImage($thumbnail, 200, 100, 'blue');
  }

  /**
   * Tests that the configured width is used.
   */
  public function testConfiguredWidth() {
    $this->requireTiffSupport();
    $this->config('media_thumbnails.settings')->set('width', 300)->save();
    $this->createTiffFile('scan.tif', 1200, 600, ['red']);

    $thumbnail = $this->createThumbnail('public://scan.tif');
    $this->assertImage($thumbnail, 300, 150, 'red');
  }

  /**
   * Tests that a multi-page TIFF gets a thumbnail of its first page.
   */
  public function testMultiPageTiffUsesFirstPage() {
    $this->requireTiffSupport();
    $this->createTiffFile('pages.tif', 800, 400, ['lime', 'blue', 'red']);

    $thumbnail = $this->createThumbnail('public://pages.tif');
    $this->assertImage($thumbnail, 500, 250, 'lime');
  }

  /**
   * Tests a file name with spaces and shell characters.
   */
  public function testFileNameWithSpaces() {
    $this->requireTiffSupport();
    $this->createTiffFile('page 1 (recto);.tif', 800, 400, ['blue']);

    $thumbnail = $this->createThumbnail('public://page 1 (recto);.tif');
    $this->assertSame('public://page 1 (recto);.tif.jpg', $thumbnail->getFileUri());
    $this->assertImage($thumbnail, 500, 250, 'blue');
  }

  /**
   * Tests a TIFF that can be read but not written as a JPEG.
   *
   * JPEG images can't be taller than 65500 pixels, so a narrow, very tall
   * scan (narrower than the thumbnail width, so it isn't scaled down) can't be
   * converted. The media item must still save, keeping its default thumbnail.
   */
  public function testTiffTooTallForJpeg() {
    $this->requireTiffSupport();
    $file = $this->createTiffFile('scroll.tif', 10, 70000, ['red']);

    $this->assertNull($this->createThumbnail('public://scroll.tif'));
    $this->assertWarningLogged();

    $media = $this->createMedia($file);
    $this->assertSame('generic.png', $media->get('thumbnail')->entity->getFilename());
    $this->assertFileDoesNotExist('public://scroll.tif.jpg');
  }

  /**
   * Tests a file with TIFF's name and MIME type but no image data.
   */
  public function testCorruptTiff() {
    file_put_contents('public://broken.tif', "II*\0 this is not an image");
    $this->assertBrokenFileHandled('public://broken.tif');
  }

  /**
   * Tests an empty TIFF file.
   */
  public function testEmptyTiff() {
    file_put_contents('public://empty.tif', '');
    $this->assertBrokenFileHandled('public://empty.tif');
  }

  /**
   * Tests a TIFF media item whose file is missing on disk.
   */
  public function testMissingTiff() {
    $this->assertBrokenFileHandled('public://missing.tif');
  }

  /**
   * Tests uploading a broken TIFF through the media form.
   */
  public function testUploadBrokenTiffThroughForm() {
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'create document media',
      'update any media',
      'view media',
    ]));
    $path = $this->container->get('file_system')->realpath('public://') . '/upload.tif';
    file_put_contents($path, "II*\0 this is not an image");

    $this->drupalGet('media/add/document');
    $this->submitForm([
      'name[0][value]' => 'Broken upload',
      'files[field_media_file_0]' => $path,
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Document Broken upload has been created.');

    $media = $this->container->get('entity_type.manager')->getStorage('media')
      ->loadByProperties(['name' => 'Broken upload']);
    $this->assertCount(1, $media);
    $this->assertSame('generic.png', reset($media)->get('thumbnail')->entity->getFilename());
  }

  /**
   * Checks that a broken source file gives no thumbnail and no error.
   *
   * The plugin returns no thumbnail; a media item with the file saves with
   * its default thumbnail, and its edit form loads.
   *
   * @param string $uri
   *   The URI of the broken file.
   */
  protected function assertBrokenFileHandled(string $uri): void {
    $this->assertNull($this->createThumbnail($uri));
    if (extension_loaded('imagick')) {
      $this->assertWarningLogged();
    }

    $file = $this->saveFile($uri);
    $media = $this->createMedia($file);
    $this->assertSame('generic.png', $media->get('thumbnail')->entity->getFilename());
    $this->assertFileDoesNotExist($uri . '.jpg');

    $this->drupalLogin($this->rootUser);
    $this->drupalGet($media->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Checks that the plugin logged a warning.
   */
  protected function assertWarningLogged(): void {
    $count = $this->container->get('database')->select('watchdog', 'w')
      ->condition('type', 'media thumbnails')
      ->condition('severity', RfcLogLevel::WARNING)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertGreaterThan(0, $count);
  }

  /**
   * Checks a thumbnail's format, size and colour.
   *
   * @param \Drupal\file\FileInterface $thumbnail
   *   The thumbnail file.
   * @param int $width
   *   The expected width.
   * @param int $height
   *   The expected height.
   * @param string $color
   *   The expected colour of its centre pixel.
   */
  protected function assertImage(FileInterface $thumbnail, int $width, int $height, string $color): void {
    $path = $this->container->get('file_system')->realpath($thumbnail->getFileUri());
    $info = getimagesize($path);
    $this->assertSame([$width, $height, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
    $image = new \Imagick($path);
    $pixel = $image->getImagePixelColor(intdiv($width, 2), intdiv($height, 2));
    $this->assertTrue($pixel->isPixelSimilar(new \ImagickPixel($color), 0.1), $pixel->getColorAsString());
  }

  /**
   * Skips the test unless Imagick can read and write TIFF and JPEG.
   */
  protected function requireTiffSupport(): void {
    if (!extension_loaded('imagick')) {
      $this->markTestSkipped('The Imagick extension is not loaded.');
    }
    if (!\Imagick::queryFormats('TIFF') || !\Imagick::queryFormats('JPEG')) {
      $this->markTestSkipped('ImageMagick has no TIFF or JPEG support.');
    }
  }

  /**
   * Writes a TIFF in public:// and creates its file entity.
   *
   * @param string $filename
   *   The file name.
   * @param int $width
   *   The image width.
   * @param int $height
   *   The image height.
   * @param string[] $colors
   *   The colour of each page.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file entity.
   */
  protected function createTiffFile(string $filename, int $width, int $height, array $colors): FileInterface {
    $image = new \Imagick();
    foreach ($colors as $color) {
      $image->newImage($width, $height, new \ImagickPixel($color));
      $image->setImageFormat('tiff');
    }
    $path = $this->container->get('file_system')->realpath('public://') . '/' . $filename;
    $this->assertTrue($image->writeImages($path, TRUE));
    return $this->saveFile('public://' . $filename);
  }

  /**
   * Saves a permanent TIFF file entity.
   *
   * @param string $uri
   *   The file URI.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file entity.
   */
  protected function saveFile(string $uri): FileInterface {
    $file = File::create([
      'uri' => $uri,
      'filename' => basename($uri),
      'filemime' => 'image/tiff',
    ]);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Creates and saves a media item for a file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The source file.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media item.
   */
  protected function createMedia(FileInterface $file): MediaInterface {
    $media = Media::create([
      'bundle' => $this->mediaType->id(),
      'name' => $file->getFilename(),
      'field_media_file' => $file->id(),
    ]);
    $media->save();
    return $media;
  }

  /**
   * Runs the plugin on a file, as media_thumbnails does.
   *
   * @param string $uri
   *   The source file URI.
   *
   * @return \Drupal\file\FileInterface|null
   *   The thumbnail file, or NULL.
   */
  protected function createThumbnail(string $uri): ?FileInterface {
    $configuration = $this->config('media_thumbnails.settings')->get();
    return $this->container->get('plugin.manager.media_thumbnail')
      ->createInstance('media_thumbnail_tiff', $configuration)
      ->createThumbnail($uri);
  }

}
