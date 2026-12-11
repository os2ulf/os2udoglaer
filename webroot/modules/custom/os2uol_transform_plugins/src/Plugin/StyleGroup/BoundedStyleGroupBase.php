<?php

namespace Drupal\os2uol_transform_plugins\Plugin\StyleGroup;

use Drupal\image_style_generator\StyleGroupBase;

/**
 * Caps generated widths at 1920 pixels and fixed crop heights at 1080.
 */
abstract class BoundedStyleGroupBase extends StyleGroupBase {

  /**
   * Fits a crop within 1920x1080 while retaining its aspect ratio.
   */
  protected function limitDimensions(array $crop): array {
    $ratio = min(1, 1920 / $crop['width'], isset($crop['height']) ? 1080 / $crop['height'] : 1);
    foreach (['width', 'height'] as $dimension) {
      if (isset($crop[$dimension])) {
        $crop[$dimension] = max(1, (int) ceil($crop[$dimension] * $ratio));
      }
    }
    return $crop;
  }

}
