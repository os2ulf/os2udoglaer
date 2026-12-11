<?php

declare(strict_types=1);

namespace Drupal\os2uol_image;

/**
 * Creates smaller static raster images without overwriting their source.
 */
final class OriginalImageResizer {

  /**
   * Reads dimensions without decoding pixels; rejects unsafe image formats.
   */
  public function inspect(string $path): array {
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], TRUE)) {
      throw new \RuntimeException('Only static JPEG, PNG and WebP images are supported.');
    }
    // GD would discard animation. Detect animation chunks without loading the
    // entire compressed file into memory. GIFs are deliberately unsupported.
    if ($info[2] !== IMAGETYPE_JPEG) {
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
    // Removing EXIF from an oriented JPEG changes its displayed orientation.
    // Leave these files for manual review rather than silently rotating them.
    if ($info[2] === IMAGETYPE_JPEG) {
      if (!function_exists('exif_read_data')) {
        throw new \RuntimeException('The EXIF extension is required to safely process JPEGs.');
      }
      $exif = @exif_read_data($path);
      if (($exif['Orientation'] ?? 1) != 1) {
        throw new \RuntimeException('JPEG has EXIF orientation; normalise its orientation before resizing.');
      }
    }
    return ['width' => $info[0], 'height' => $info[1], 'type' => $info[2]];
  }

  /**
   * Calculates a bounding box, retaining aspect ratio and never upscaling.
   */
  public function dimensions(int $width, int $height, int $maxWidth, int $maxHeight): array {
    if (min($width, $height, $maxWidth, $maxHeight) < 1) {
      throw new \InvalidArgumentException('Image dimensions must be positive.');
    }
    $ratio = min(1, $maxWidth / $width, $maxHeight / $height);
    return [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];
  }

  /**
   * Refuses to reduce an original below any referencing image field's minimum.
   */
  public function assertMinimumDimensions(int $width, int $height, array $minimums): void {
    foreach ($minimums as $field => $minimum) {
      [$min_width, $min_height] = array_map('intval', explode('x', $minimum));
      if ($width < $min_width || $height < $min_height) {
        throw new \RuntimeException("Resized image {$width}x{$height} would be below the $minimum minimum for $field; original left unchanged.");
      }
    }
  }

  /**
   * Writes to a separate file using the site's unchanged JPEG quality setting.
   */
  public function resize(string $source, string $destination, array $info, int $width, int $height, int $jpegQuality): void {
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
        IMAGETYPE_JPEG => imagejpeg($output, $destination, $jpegQuality),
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
