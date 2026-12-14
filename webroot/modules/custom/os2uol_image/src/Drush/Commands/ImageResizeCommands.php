<?php

declare(strict_types=1);

namespace Drupal\os2uol_image\Drush\Commands;

use Drupal\os2uol_image\ImageMetadataUpdater;
use Drupal\os2uol_image\OriginalImageResizer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Resizes managed original images in a single run, reading 50 records at a time.
 */
final class ImageResizeCommands extends DrushCommands {

  /**
   * Preview existing images, or replace oversized originals with --apply.
   */
  #[CLI\Command(name: 'os2uol:image-resize')]
  #[CLI\Option(name: 'apply', description: 'Replace originals. Omit for a read-only preview.')]
  #[CLI\Option(name: 'max-width', description: 'Preferred maximum width in pixels. Image field minimums take precedence.')]
  #[CLI\Option(name: 'max-height', description: 'Preferred maximum height in pixels. Image field minimums take precedence.')]
  #[CLI\Option(name: 'limit', description: 'Maximum file records to inspect (0 = all).')]
  #[CLI\Option(name: 'after', description: 'Only inspect file IDs greater than this ID.')]
  #[CLI\Usage(name: 'drush os2uol:image-resize --apply', description: 'Resize all qualifying images in one run.')]
  #[CLI\Usage(name: 'drush os2uol:image-resize --limit=100', description: 'Preview the first 100 image records.')]
  public function resize(array $options = ['apply' => FALSE, 'max-width' => 1920, 'max-height' => 1080, 'limit' => 0, 'after' => 0]): int {
    foreach (['max-width', 'max-height', 'limit', 'after'] as $key) {
      if (filter_var($options[$key], FILTER_VALIDATE_INT) === FALSE || (int) $options[$key] < (in_array($key, ['limit', 'after'], TRUE) ? 0 : 1)) {
        throw new \InvalidArgumentException("Invalid --$key value.");
      }
    }
    $lock = \Drupal::lock();
    if (!$lock->acquire('os2uol_image.resize', 86400)) {
      throw new \RuntimeException('Another image resize command is running.');
    }
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $resizer = new OriginalImageResizer();
    $metadata = new ImageMetadataUpdater();
    $last = (int) $options['after'];
    $count = $changed = $errors = $saved = 0;
    $keptForMinimums = 0;
    $maxWidth = (int) $options['max-width'];
    $maxHeight = (int) $options['max-height'];
    $apply = (bool) $options['apply'];
    $quality = (int) \Drupal::config('system.image.gd')->get('jpeg_quality');
    $this->io()->note(($apply ? 'APPLY' : 'PREVIEW: no files will change') . "; preferred box {$maxWidth}x{$maxHeight}; JPEG quality $quality (unchanged).");
    try {
      do {
        $remaining = $options['limit'] ? min(50, (int) $options['limit'] - $count) : 50;
        if ($remaining < 1) {
          break;
        }
        $ids = $storage->getQuery()->accessCheck(FALSE)
          ->condition('status', 1)
          ->condition('filemime', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], 'IN')
          ->condition('fid', $last, '>')->sort('fid')->range(0, $remaining)->execute();
        if (!$ids) {
          break;
        }
        $last = (int) end($ids);
        foreach ($storage->loadMultiple($ids) as $file) {
          $fid = (int) $file->id();
          $count++;
          $uri = $file->getFileUri();
          $temporary = NULL;
          try {
            if (!preg_match('@^(public|private)://@', $uri)) {
              throw new \RuntimeException('Only local public/private files are supported.');
            }
            $path = \Drupal::service('file_system')->realpath($uri);
            if (!$path || !is_file($path) || is_link($path)) {
              throw new \RuntimeException('Missing file or unsupported symbolic link.');
            }
            $info = $resizer->inspect($path);
            $before = filesize($path);
            if ($before === FALSE) {
              throw new \RuntimeException('Cannot read original file size.');
            }
            // Field dimensions and focal points refer to encoded pixels. For
            // quarter-turn orientations, swap the display box into those axes.
            [$boxWidth, $boxHeight] = $info['orientation'] >= 5 ? [$maxHeight, $maxWidth] : [$maxWidth, $maxHeight];
            if ($info['width'] <= $boxWidth && $info['height'] <= $boxHeight && $before <= OriginalImageResizer::TARGET_BYTES) {
              continue;
            }
            $minimums = $metadata->getMinimumDimensions($file);
            [$width, $height] = $resizer->dimensions($info['width'], $info['height'], $boxWidth, $boxHeight, $minimums, $before);
            if ($width === $info['width'] && $height === $info['height']) {
              $keptForMinimums++;
              $this->io()->writeln("$fid $uri: kept at {$width}x{$height}; cannot reduce further with field minimums " . implode(', ', array_unique($minimums)) . '.');
              continue;
            }
            $this->io()->writeln("$fid $uri: {$info['width']}x{$info['height']} -> {$width}x{$height}; original $before bytes");
            if (!$apply) {
              $changed++;
              continue;
            }
            // Keep the output on the same filesystem for atomic replacement.
            $temporary = tempnam(dirname($path), '.os2uol-resize-');
            if (!$temporary || dirname($temporary) !== dirname($path)) {
              throw new \RuntimeException('Cannot create resized output beside the original.');
            }
            while (TRUE) {
              $resizer->resize($path, $temporary, $info, $width, $height, $quality);
              clearstatcache(TRUE, $temporary);
              $after = filesize($temporary);
              if (!$after) {
                throw new \RuntimeException('Cannot verify resized file size.');
              }
              if ($after <= OriginalImageResizer::TARGET_BYTES) {
                break;
              }
              // Refine the estimate using measured bytes, always re-encoding
              // the original. Field minimums can keep a result over 10 MiB.
              [$boxWidth, $boxHeight] = $resizer->dimensions($width, $height, $width, $height, $minimums, $after);
              $next = $resizer->dimensions($info['width'], $info['height'], $boxWidth, $boxHeight, $minimums);
              if ($next === [$width, $height]) {
                break;
              }
              [$width, $height] = $next;
            }
            if ($after >= $before) {
              $this->io()->writeln('  Skipped: resizing did not reduce file size.');
              continue;
            }
            $permissions = fileperms($path);
            if ($permissions === FALSE || !chmod($temporary, $permissions & 0777)) {
              throw new \RuntimeException('Cannot preserve file permissions.');
            }
            // A second name for the original inode keeps rollback possible
            // without allocating another image on the uploads mount.
            $originalLink = dirname($path) . '/.os2uol-original-' . $fid;
            if (!@link($path, $originalLink)) {
              throw new \RuntimeException("Cannot create rollback link at $originalLink. Original left in place.");
            }
            $replaced = FALSE;
            try {
              $transaction = \Drupal::database()->startTransaction();
              if (!rename($temporary, $path)) {
                throw new \RuntimeException('Cannot replace original.');
              }
              $replaced = TRUE;
              clearstatcache(TRUE, $path);
              $metadata->update($file, $info, $width, $height);
              unset($transaction);
            }
            catch (\Throwable $e) {
              try {
                if (isset($transaction)) {
                  $transaction->rollBack();
                  unset($transaction);
                }
              }
              finally {
                if ($replaced) {
                  if (!rename($originalLink, $path)) {
                    throw new \RuntimeException("Restore failed. Original retained at $originalLink.", 0, $e);
                  }
                }
                else {
                  unlink($originalLink);
                }
              }
              throw $e;
            }
            $released = unlink($originalLink);
            $changed++;
            // Flush only this file's derivatives; Drupal rebuilds them on demand.
            foreach (\Drupal::entityTypeManager()->getStorage('image_style')->loadMultiple() as $style) {
              $style->flush($uri);
            }
            if (!$released) {
              throw new \RuntimeException("Resize committed, but the original still occupies space at $originalLink.");
            }
            $saved += $before - $after;
            $this->io()->writeln("  {$width}x{$height}, $after bytes. Saved " . ($before - $after) . ' bytes.');
          }
          catch (\Throwable $e) {
            $errors++;
            $this->logger()->warning("$fid $uri: {$e->getMessage()}");
          }
          finally {
            if ($temporary && is_file($temporary)) {
              unlink($temporary);
            }
          }
        }
        $storage->resetCache($ids);
      } while (count($ids) === $remaining);
    }
    finally {
      $lock->release('os2uol_image.resize');
    }
    $summary = "Inspected $count; " . ($apply ? 'resized' : 'would resize') . " $changed; kept for field minimums $keptForMinimums; skipped/errors $errors; saved $saved bytes.";
    if ($options['limit'] && $count) {
      $summary .= " Last file ID: $last.";
    }
    if ($errors) {
      $this->io()->warning($summary);
    }
    else {
      $this->io()->success($summary);
    }
    return $errors ? 1 : 0;
  }

}
