<?php

declare(strict_types=1);

namespace Drupal\Tests\os2uol_image\Unit;

use Drupal\os2uol_image\Drush\Commands\ImageResizeCommands;
use Drupal\os2uol_image\OriginalImageResizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests actual GD image processing and non-destructive resize decisions.
 */
final class OriginalImageResizerTest extends TestCase {

  private string $directory;
  private OriginalImageResizer $resizer;

  protected function setUp(): void {
    parent::setUp();
    if (!extension_loaded('gd')) {
      self::markTestSkipped('GD is required for image processing.');
    }
    $this->directory = sys_get_temp_dir() . '/os2uol-phpunit-' . bin2hex(random_bytes(6));
    mkdir($this->directory);
    $this->resizer = new OriginalImageResizer();
  }

  protected function tearDown(): void {
    if (isset($this->directory)) {
      foreach (glob($this->directory . '/*') as $file) {
        unlink($file);
      }
      rmdir($this->directory);
    }
    parent::tearDown();
  }

  public static function dimensionCases(): array {
    return [
      'landscape' => [6000, 4000, [1920, 1280]],
      'portrait' => [4000, 6000, [1280, 1920]],
      'square' => [4000, 4000, [1920, 1920]],
      'small image is not enlarged' => [640, 480, [640, 480]],
      'legacy original within preferred box' => [1800, 1600, [1800, 1600]],
    ];
  }

  #[DataProvider('dimensionCases')]
  public function testAspectRatioAndMaximumDimensions(int $width, int $height, array $expected): void {
    self::assertSame($expected, $this->resizer->dimensions($width, $height, 1920, 1920));
  }

  public function testInvalidDimensionsAreRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->resizer->dimensions(0, 4000, 1920, 1920);
  }

  public static function fieldMinimumCases(): array {
    return [
      'staging course poster' => [9921, 14031, ['1584x700'], [1584, 2240]],
      'staging internship banner' => [16667, 5333, ['1584x700'], [2188, 700]],
      'staging course portrait' => [4573, 5844, ['1584x700'], [1584, 2024]],
      'target meets both minimums' => [4000, 3000, ['1920x1080', '1584x700'], [1920, 1440]],
      'different fields constrain different axes' => [5000, 1000, ['1920x200', '500x700'], [3500, 700]],
      'source already below required height' => [4000, 600, ['1584x700'], [4000, 600]],
      'one pixel wide, unrestricted' => [1, 10000, [], [1, 1920]],
      'one pixel high, unrestricted' => [10000, 1, [], [1920, 1]],
    ];
  }

  #[DataProvider('fieldMinimumCases')]
  public function testMinimumAwareTargetIsStableOnRerun(int $width, int $height, array $minimums, array $expected): void {
    $target = $this->resizer->dimensions($width, $height, 1920, 1920, $minimums);
    self::assertSame($expected, $target);
    self::assertSame($target, $this->resizer->dimensions($target[0], $target[1], 1920, 1920, $minimums));
  }

  public function testCommandDefaultsPreferFullHd(): void {
    $defaults = (new \ReflectionMethod(ImageResizeCommands::class, 'resize'))->getParameters()[0]->getDefaultValue();
    self::assertSame(0, $defaults['after']);
    self::assertSame(0, $defaults['limit']);
    self::assertSame(1920, $defaults['max-width']);
    self::assertSame(1080, $defaults['max-height']);
  }

  public static function imageFormats(): array {
    return ['JPEG' => ['jpg'], 'PNG' => ['png'], 'WebP' => ['webp']];
  }

  #[DataProvider('imageFormats')]
  public function testResizePreservesFormatSourceTransparencyAndJpegQuality(string $extension): void {
    $source = $this->createImage($extension);
    $target = $this->directory . '/output.' . $extension;
    $hash = hash_file('sha256', $source);
    $info = $this->resizer->inspect($source);
    [$width, $height] = $this->resizer->dimensions($info['width'], $info['height'], 1920, 1920);
    $this->resizer->resize($source, $target, $info, $width, $height, 100);
    $new = getimagesize($target);
    self::assertSame([1920, 1280, $info['type']], array_slice($new, 0, 3));
    self::assertSame($hash, hash_file('sha256', $source), 'The source must not be overwritten.');
    if ($extension === 'png') {
      $png = imagecreatefrompng($target);
      self::assertSame(100, imagecolorat($png, 10, 10) >> 24, 'PNG transparency must survive resizing.');
      imagedestroy($png);
    }
    if ($extension === 'jpg') {
      $decoded = imagecreatefromjpeg($source);
      $expected = imagecreatetruecolor(1920, 1280);
      imagecopyresampled($expected, $decoded, 0, 0, 0, 0, 1920, 1280, 2400, 1600);
      imagejpeg($expected, $this->directory . '/expected.jpg', 100);
      self::assertSame(hash_file('sha256', $this->directory . '/expected.jpg'), hash_file('sha256', $target), 'The existing JPEG quality must reach the encoder unchanged.');
      imagedestroy($decoded);
      imagedestroy($expected);
    }
  }

  public function testAnimatedPngIsRejected(): void {
    $png = file_get_contents($this->createImage('png'));
    $chunk = 'acTL' . pack('NN', 2, 0);
    $path = $this->directory . '/animated.png';
    file_put_contents($path, substr($png, 0, 33) . pack('N', 8) . $chunk . pack('N', crc32($chunk)) . substr($png, 33));
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Animated');
    $this->resizer->inspect($path);
  }

  #[DataProvider('jpegOrientations')]
  public function testExifOrientationSurvivesResize(int $orientation): void {
    $jpeg = file_get_contents($this->createImage('jpg'));
    $exif = "Exif\0\0II" . pack('vVv', 42, 8, 1) . pack('vvVvvV', 0x112, 3, 1, $orientation, 0, 0);
    $path = $this->directory . '/oriented.jpg';
    file_put_contents($path, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
    $info = $this->resizer->inspect($path);
    $target = $this->directory . '/resized.jpg';
    $this->resizer->resize($path, $target, $info, 1200, 800, 95);
    self::assertSame($orientation, $this->resizer->inspect($target)['orientation']);
    self::assertSame([1200, 800], array_slice(getimagesize($target), 0, 2));
  }

  public static function jpegOrientations(): array {
    return [[2], [3], [4], [5], [6], [7], [8]];
  }

  public function testLargeFileWithinDisplayBoxUsesByteTargetAndHonorsFieldMinimums(): void {
    $bytes = 4 * OriginalImageResizer::TARGET_BYTES;
    self::assertSame([480, 540], $this->resizer->dimensions(960, 1080, 1920, 1080, [], $bytes));
    self::assertSame([768, 864], $this->resizer->dimensions(960, 1080, 1920, 1080, ['768x432'], $bytes));
  }

  public function testCorruptInputIsRejected(): void {
    $path = $this->directory . '/invalid.png';
    file_put_contents($path, 'invalid');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Only JPEG');
    $this->resizer->inspect($path);
  }

  public function testMemoryGuardRunsBeforeDecoding(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Insufficient PHP memory');
    $this->resizer->resize('not-decoded.png', $this->directory . '/unsafe.png', ['width' => 50000, 'height' => 50000, 'type' => IMAGETYPE_PNG], 1920, 1920, 100);
  }

  private function createImage(string $extension): string {
    if ($extension === 'jpg' && !extension_loaded('exif')) {
      self::markTestSkipped('EXIF is required for safe JPEG inspection.');
    }
    if ($extension === 'webp' && !function_exists('imagewebp')) {
      self::markTestSkipped('WebP support is required.');
    }
    $image = imagecreatetruecolor(2400, 1600);
    imagealphablending($image, FALSE);
    imagesavealpha($image, TRUE);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 20, 90, 130, 100));
    $path = $this->directory . '/source.' . $extension;
    match ($extension) {
      'jpg' => imagejpeg($image, $path),
      'png' => imagepng($image, $path),
      'webp' => imagewebp($image, $path),
    };
    imagedestroy($image);
    return $path;
  }

}
