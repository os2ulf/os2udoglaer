<?php

namespace Drupal\os2uol_transform_plugins\Plugin\StyleGroup;

use Drupal\image_style_generator\StyleViewModeInterface;

/**
 * @StyleGroup(
 *  id = "image_16_9",
 *  title = "Image 16 by 9",
 *  view_modes = {
 *    "full_width",
 *    "width_100",
 *    "width_66",
 *    "width_50",
 *    "width_33"
 *  }
 * )
 */
class Image16by9 extends BoundedStyleGroupBase {

  public function getCrop(string $breakpoint, int $width, int $multiplier, ?StyleViewModeInterface $view_mode = NULL): array {
    // The generator has already applied the pixel-density multiplier.
    $calculated_width = $width;

    return $this->limitDimensions([
      'width' => $calculated_width,
      'height' => $calculated_width / 16 * 9
    ]);
  }

}
