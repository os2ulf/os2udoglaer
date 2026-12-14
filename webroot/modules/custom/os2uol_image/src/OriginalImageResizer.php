<?php

declare(strict_types=1);

namespace Drupal\os2uol_image;

use Symfony\Component\Process\Process;

/**
 * Creates smaller raster images without overwriting their source.
 */
final class OriginalImageResizer {

  public const TARGET_BYTES = 10 * 1024 * 1024;

  /**
   * Reads dimensions without decoding pixels; rejects unsafe image formats.
   */
  public function inspect(string $path): array {
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], TRUE)) {
      throw new \RuntimeException('Only JPEG, PNG, WebP and GIF images are supported.');
    }
    // GD would discard animation. Detect animation chunks without loading the
    // entire compressed file into memory. GIFs use an animation-aware encoder.
    if (in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_WEBP], TRUE)) {
      $handle = fopen($path, 'rb');
      try {
        $png = $info[2] === IMAGETYPE_PNG;
        fseek($handle, $png ? 8 : 12);
        while (!feof($handle)) {
          $header = fread($handle, 8);
          if (strlen($header) !== 8) {
            break;
          }
          $type = $png ? substr($header, 4, 4) : substr($header, 0, 4);
          $length = unpack($png ? 'N' : 'V', $png ? substr($header, 0, 4) : substr($header, 4, 4))[1];
          if (in_array($type, ['acTL', 'ANIM', 'ANMF'], TRUE)) {
            throw new \RuntimeException('Animated images are left unchanged.');
          }
          if ($length > filesize($path) || fseek($handle, $length + ($png ? 4 : ($length % 2)), SEEK_CUR) !== 0) {
            throw new \RuntimeException('Invalid image chunk.');
          }
        }
      }
      finally {
        fclose($handle);
      }
    }
    $orientation = 1;
    if ($info[2] === IMAGETYPE_JPEG) {
      if (!function_exists('exif_read_data')) {
        throw new \RuntimeException('The EXIF extension is required to safely process JPEGs.');
      }
      $exif = @exif_read_data($path);
      $orientation = (int) ($exif['Orientation'] ?? 1);
      if ($orientation < 1 || $orientation > 8) {
        throw new \RuntimeException('Invalid JPEG EXIF orientation.');
      }
    }
    return ['width' => $info[0], 'height' => $info[1], 'type' => $info[2], 'orientation' => $orientation];
  }

  /**
   * Fits the preferred box, scaling up the target to meet every field minimum.
   */
  public function dimensions(int $width, int $height, int $maxWidth, int $maxHeight, array $minimums = [], int $bytes = 0): array {
    if (min($width, $height, $maxWidth, $maxHeight) < 1) {
      throw new \InvalidArgumentException('Image dimensions must be positive.');
    }
    $ratio = min($maxWidth / $width, $maxHeight / $height);
    if ($bytes > self::TARGET_BYTES) {
      // Estimate the pixel-area reduction needed at the existing quality.
      $longest = max($width, $height);
      // Reduce the longest edge by at least 2% on each encoding attempt.
      $ratio = min($ratio, sqrt(self::TARGET_BYTES / $bytes), floor(0.98 * $longest) / $longest);
    }
    foreach ($minimums as $minimum) {
      [$min_width, $min_height] = array_map('intval', explode('x', $minimum));
      $ratio = max($ratio, $min_width / $width, $min_height / $height);
    }
    // A source already at or below a required edge cannot shrink any further.
    $ratio = min(1, $ratio);
    return [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];
  }

  /**
   * Writes to a separate file using the site's unchanged JPEG quality setting.
   */
  public function resize(string $source, string $destination, array $info, int $width, int $height, int $jpegQuality): void {
    if ($info['type'] === IMAGETYPE_GIF) {
      // Preserve timing and keep empty frames when optimizing delta frames.
      $process = new Process(['gifsicle', '--conserve-memory', '-O2', '--optimize=keep-empty', '--resize', "{$width}x{$height}", '--output', $destination, '--', $source]);
      $process->setTimeout(NULL)->mustRun();
      $check = @getimagesize($destination);
      if (!$check || $check[0] !== $width || $check[1] !== $height || $check[2] !== IMAGETYPE_GIF || file_get_contents($destination, FALSE, NULL, -1) !== "\x3b") {
        throw new \RuntimeException('The resized GIF failed verification.');
      }
      return;
    }
    // Compressed file size does not predict decoded memory use. Allow room for
    // both pixel buffers and library overhead before invoking GD.
    $limit = ini_get('memory_limit') === '-1' ? 0 : \Drupal\Component\Utility\Bytes::toNumber(ini_get('memory_limit'));
    $needed = ($info['width'] * $info['height'] + $width * $height) * 8 + 32 * 1024 * 1024;
    if ($limit > 0 && memory_get_usage(TRUE) + $needed > $limit) {
      throw new \RuntimeException('Insufficient PHP memory to decode this image; retry with a higher CLI memory limit.');
    }
    $image = match ($info['type']) {
      IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
      IMAGETYPE_PNG => @imagecreatefrompng($source),
      IMAGETYPE_WEBP => @imagecreatefromwebp($source),
    };
    if (!$image) {
      throw new \RuntimeException('GD could not decode the image.');
    }
    $output = imagecreatetruecolor($width, $height);
    try {
      imagealphablending($output, FALSE);
      imagesavealpha($output, TRUE);
      if (!imagecopyresampled($output, $image, 0, 0, 0, 0, $width, $height, $info['width'], $info['height'])) {
        throw new \RuntimeException('GD could not resize the image.');
      }
      $saved = match ($info['type']) {
        IMAGETYPE_JPEG => $this->writeJpeg($output, $destination, $jpegQuality, $info['orientation']),
        IMAGETYPE_PNG => imagepng($output, $destination, 9),
        IMAGETYPE_WEBP => imagewebp($output, $destination),
      };
      $check = @getimagesize($destination);
      if (!$saved || !$check || $check[0] !== $width || $check[1] !== $height || $check[2] !== $info['type'] || !$this->hasCompleteOutput($destination, $info['type'])) {
        throw new \RuntimeException('The resized image failed verification.');
      }
    }
    finally {
      imagedestroy($image);
      imagedestroy($output);
    }
  }

  /**
   * Retains the display orientation and the coordinate system of Drupal crops.
   */
  private function writeJpeg(\GdImage $image, string $path, int $quality, int $orientation): bool {
    if ($orientation === 1) {
      return imagejpeg($image, $path, $quality);
    }

    // GD drops EXIF. Insert a minimal APP1 segment after the JPEG signature
    // with just the TIFF orientation entry, then copy the encoded pixel data.
    $exif = "Exif\0\0II" . pack('vVv', 42, 8, 1) . pack('vvVvvV', 0x0112, 3, 1, $orientation, 0, 0);
    $header = "\xff\xd8\xff\xe1" . pack('n', strlen($exif) + 2) . $exif;
    $jpeg = fopen('php://memory', 'w+b');
    try {
      if (!imagejpeg($image, $jpeg, $quality) || !rewind($jpeg) || fread($jpeg, 2) !== "\xff\xd8") {
        return FALSE;
      }
      $file = fopen($path, 'wb');
      if (!$file) {
        return FALSE;
      }
      try {
        return fwrite($file, $header) === strlen($header)
          && stream_copy_to_stream($jpeg, $file) === fstat($jpeg)['size'] - 2
          && fflush($file);
      }
      finally {
        fclose($file);
      }
    }
    finally {
      fclose($jpeg);
    }
  }

  /**
   * Detects a short write even when GD produced a valid image header.
   */
  private function hasCompleteOutput(string $path, int $type): bool {
    if ($type === IMAGETYPE_WEBP) {
      // The RIFF header declares the file length excluding its first 8 bytes.
      $length = file_get_contents($path, FALSE, NULL, 4, 4);
      clearstatcache(TRUE, $path);
      return $length !== FALSE && strlen($length) === 4 && filesize($path) === unpack('V', $length)[1] + 8;
    }
    // GD terminates a JPEG with EOI and a PNG with the complete IEND chunk.
    $end = $type === IMAGETYPE_JPEG ? "\xff\xd9" : "\x00\x00\x00\x00IEND\xae\x42\x60\x82";
    return file_get_contents($path, FALSE, NULL, -strlen($end)) === $end;
  }

}
