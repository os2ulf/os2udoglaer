<?php

declare(strict_types=1);

namespace Drupal\os2uol_image\Drush\Commands;

use Drupal\os2uol_image\ImageMetadataUpdater;
use Drupal\os2uol_image\OriginalImageResizer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Resizes managed original images in bounded, restartable batches.
 */
final class ImageResizeCommands extends DrushCommands {

  /**
   * Preview existing images, or replace oversized originals with --apply.
   */
  #[CLI\Command(name: 'os2uol:image-resize')]
  #[CLI\Option(name: 'apply', description: 'Replace originals. Omit for a read-only preview.')]
  #[CLI\Option(name: 'max-width', description: 'Maximum width in pixels.')]
  #[CLI\Option(name: 'max-height', description: 'Maximum height in pixels.')]
  #[CLI\Option(name: 'limit', description: 'Maximum file records to inspect (0 = all).')]
  #[CLI\Option(name: 'after', description: 'Only inspect file IDs greater than this ID.')]
  #[CLI\Usage(name: 'drush os2uol:image-resize --limit=100', description: 'Preview the first 100 images.')]
  #[CLI\Usage(name: 'drush os2uol:image-resize --apply --limit=100 --after=500', description: 'Resize a batch after file ID 500.')]
  public function resize(array $options = ['apply' => FALSE, 'max-width' => 1920, 'max-height' => 1920, 'limit' => 0, 'after' => 0]): int {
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
    $apply = (bool) $options['apply'];
    $quality = (int) \Drupal::config('system.image.gd')->get('jpeg_quality');
    $this->io()->note(($apply ? 'APPLY' : 'PREVIEW: no files will change') . "; bounding box {$options['max-width']}x{$options['max-height']}; JPEG quality $quality (unchanged).");
    try {
      do {
        $remaining = $options['limit'] ? min(50, (int) $options['limit'] - $count) : 50;
        if ($remaining < 1) {
          break;
        }
        $ids = $storage->getQuery()->accessCheck(FALSE)
          ->condition('status', 1)
          ->condition('filemime', ['image/jpeg', 'image/png', 'image/webp'], 'IN')
          ->condition('fid', $last, '>')->sort('fid')->range(0, $remaining)->execute();
        foreach ($storage->loadMultiple($ids) as $file) {
          $last = (int) $file->id();
          $count++;
          $uri = $file->getFileUri();
          $temporary = $backup = NULL;
          $replaced = FALSE;
          try {
            if (!preg_match('@^(public|private)://@', $uri)) {
              throw new \RuntimeException('Only local public/private files are supported.');
            }
            $path = \Drupal::service('file_system')->realpath($uri);
            if (!$path || !is_file($path) || is_link($path)) {
              throw new \RuntimeException('Missing file or unsupported symbolic link.');
            }
            $info = $resizer->inspect($path);
            [$width, $height] = $resizer->dimensions($info['width'], $info['height'], (int) $options['max-width'], (int) $options['max-height']);
            if ($width === $info['width'] && $height === $info['height']) {
              continue;
            }
            $resizer->assertMinimumDimensions($width, $height, $metadata->getMinimumDimensions($file));
            $before = filesize($path);
            $this->io()->writeln("$last $uri: {$info['width']}x{$info['height']} -> {$width}x{$height}; original $before bytes");
            if (!$apply) {
              $changed++;
              continue;
            }
            // Both temporary files live beside the original for atomic rename.
            $temporary = tempnam(dirname($path), '.os2uol-resize-');
            $backup = tempnam(dirname($path), '.os2uol-original-');
            if (!$temporary || !$backup) {
              throw new \RuntimeException('Cannot create temporary files.');
            }
            $resizer->resize($path, $temporary, $info, $width, $height, $quality);
            clearstatcache(TRUE, $temporary);
            $after = filesize($temporary);
            if ($after >= $before) {
              $this->io()->writeln('  Skipped: resizing did not reduce file size.');
              continue;
            }
            $permissions = fileperms($path) & 0777;
            if (!copy($path, $backup) || !chmod($backup, $permissions) || !chmod($temporary, $permissions)) {
              throw new \RuntimeException('Cannot prepare replacement and recovery copy.');
            }
            $transaction = \Drupal::database()->startTransaction();
            try {
              if (!rename($temporary, $path)) {
                throw new \RuntimeException('Cannot replace original.');
              }
              $replaced = TRUE;
              clearstatcache(TRUE, $path);
              $metadata->update($file, $info, $width, $height);
              unset($transaction);
            }
            catch (\Throwable $e) {
              if (isset($transaction)) {
                $transaction->rollBack();
                unset($transaction);
              }
              if ($replaced && !rename($backup, $path)) {
                // Preserve the recovery copy for manual intervention.
                $recovery = $backup;
                $backup = NULL;
                throw new \RuntimeException("Restore failed; original retained at $recovery", 0, $e);
              }
              throw $e;
            }
            $changed++;
            $saved += $before - $after;
            // Flush only this file's derivatives; Drupal rebuilds them on demand.
            foreach (\Drupal::entityTypeManager()->getStorage('image_style')->loadMultiple() as $style) {
              $style->flush($uri);
            }
            $this->io()->writeln('  Saved ' . ($before - $after) . ' bytes.');
          }
          catch (\Throwable $e) {
            $errors++;
            $this->logger()->warning("$last $uri: {$e->getMessage()}");
          }
          finally {
            foreach ([$temporary, $backup] as $scratch) {
              if ($scratch && is_file($scratch)) {
                unlink($scratch);
              }
            }
          }
        }
        $storage->resetCache($ids);
      } while ($ids);
    }
    finally {
      $lock->release('os2uol_image.resize');
    }
    $summary = "Inspected $count; " . ($apply ? 'resized' : 'would resize') . " $changed; skipped/errors $errors; saved $saved bytes. Last file ID: $last. Resume with --after=$last.";
    if ($errors) {
      $this->io()->warning($summary);
    }
    else {
      $this->io()->success($summary);
    }
    return $errors ? 1 : 0;
  }

}
