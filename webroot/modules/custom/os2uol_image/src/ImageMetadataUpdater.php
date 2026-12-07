<?php

declare(strict_types=1);

namespace Drupal\os2uol_image;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\file\FileInterface;

/**
 * Updates image dimensions without resaving or republishing content.
 */
final class ImageMetadataUpdater {

  /**
   * Finds field minimums for every current and historical image reference.
   */
  public function getMinimumDimensions(FileInterface $file): array {
    $minimums = [];
    $manager = \Drupal::entityTypeManager();
    $field_manager = \Drupal::service('entity_field.manager');
    $database = \Drupal::database();
    foreach ($field_manager->getFieldMapByFieldType('image') as $entity_type => $fields) {
      $storage = $manager->getStorage($entity_type);
      if (!$storage instanceof SqlEntityStorageInterface) {
        throw new \RuntimeException("Unsupported image field storage: $entity_type.");
      }
      $mapping = $storage->getTableMapping();
      $definitions = $field_manager->getFieldStorageDefinitions($entity_type);
      foreach ($fields as $name => $info) {
        foreach ($info['bundles'] as $bundle) {
          $field = $field_manager->getFieldDefinitions($entity_type, $bundle)[$name];
          $minimum = $field->getSetting('min_resolution');
          if (!$minimum) {
            continue;
          }
          foreach ($mapping->getAllFieldTableNames($name) as $table) {
            $query = $database->select($table, 'images')
              ->condition($mapping->getColumnNames($name)['target_id'], $file->id());
            if ($mapping->requiresDedicatedTableStorage($definitions[$name])) {
              $query->condition('bundle', $bundle);
            }
            elseif ($bundle_key = $manager->getDefinition($entity_type)->getKey('bundle')) {
              $query->condition($bundle_key, $bundle);
            }
            if ($query->countQuery()->execute()->fetchField()) {
              $minimums["$entity_type.$bundle.$name"] = $minimum;
              break;
            }
          }
        }
      }
    }
    return $minimums;
  }

  /**
   * Updates current/revision image fields and pixel-based crop coordinates.
   *
   * The caller must wrap this operation in a database transaction.
   */
  public function update(FileInterface $file, array $old, int $width, int $height): void {
    $manager = \Drupal::entityTypeManager();
    $database = \Drupal::database();
    $field_manager = \Drupal::service('entity_field.manager');
    foreach ($field_manager->getFieldMapByFieldType('image') as $entity_type => $fields) {
      $storage = $manager->getStorage($entity_type);
      if (!$storage instanceof SqlEntityStorageInterface) {
        throw new \RuntimeException("Unsupported image field storage: $entity_type.");
      }
      $mapping = $storage->getTableMapping();
      $affected_ids = [];
      foreach (array_keys($fields) as $name) {
        $columns = $mapping->getColumnNames($name);
        foreach ($mapping->getAllFieldTableNames($name) as $table) {
          $id_column = $database->schema()->fieldExists($table, 'entity_id') ? 'entity_id' : $manager->getDefinition($entity_type)->getKey('id');
          $ids = $database->select($table, 'images')->fields('images', [$id_column])
            ->condition($columns['target_id'], $file->id())->distinct()->execute()->fetchCol();
          if (!$ids) {
            continue;
          }
          $database->update($table)
            ->fields([$columns['width'] => $width, $columns['height'] => $height])
            ->condition($columns['target_id'], $file->id())
            ->execute();
          $affected_ids = array_merge($affected_ids, $ids);
        }
      }
      if ($affected_ids) {
        $affected_ids = array_values(array_unique($affected_ids));
        $storage->resetCache($affected_ids);
        Cache::invalidateTags(array_map(static fn ($id) => "$entity_type:$id", $affected_ids));
      }
    }
    if ($manager->hasDefinition('crop')) {
      $storage = $manager->getStorage('crop');
      $mapping = $storage->getTableMapping();
      $affected_ids = [];
      // Crop stores coordinates in original-image pixels, including focal
      // points. Scale all revisions so revision restores remain consistent.
      foreach ($mapping->getAllFieldTableNames('uri') as $table) {
        $ids = $database->select($table, 'crops')->fields('crops', ['cid'])
          ->condition('uri', $file->getFileUri())->distinct()->execute()->fetchCol();
        if (!$ids) {
          continue;
        }
        $update = $database->update($table)->condition('uri', $file->getFileUri());
        foreach (['x' => $width / $old['width'], 'y' => $height / $old['height'], 'width' => $width / $old['width'], 'height' => $height / $old['height']] as $column => $ratio) {
          $update->expression($column, "ROUND($column * :ratio_$column)", [":ratio_$column" => $ratio]);
        }
        $update->execute();
        $affected_ids = array_merge($affected_ids, $ids);
      }
      if ($affected_ids) {
        $affected_ids = array_values(array_unique($affected_ids));
        $storage->resetCache($affected_ids);
        Cache::invalidateTags(array_map(static fn ($id) => "crop:$id", $affected_ids));
      }
    }
    $file->save();
  }

}
