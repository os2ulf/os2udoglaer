<?php

declare(strict_types=1);

namespace Drupal\Tests\os2uol_image\Unit;

use Drupal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests exported upload/display configuration and the PHP style generators.
 */
final class ImageConfigurationTest extends TestCase {

  public function testExportedDisplayStylesStayWithinTheirBounds(): void {
    $root = OS2UOL_TEST_ROOT;
    foreach (glob("$root/config/sync/image.style.*.yml") as $path) {
      $style = Yaml::parseFile($path);
      foreach ($style['effects'] as $effect) {
        $data = $effect['data'];
        self::assertTrue(($data['width'] ?? 0) <= 1920 && ($data['height'] ?? 0) <= 1080, "Oversized style: $path");
        if ($effect['id'] === 'image_scale') {
          $isWideOrGeneratedScale = $style['name'] === 'wide' || str_starts_with($style['name'], 'isg_image_scale_');
          if ($isWideOrGeneratedScale || str_ends_with($style['name'], '_flex_height')) {
            self::assertNull($data['height'], "Expected width-only scaling: $path");
          }
          else {
            self::assertTrue(!empty($data['height']), "Unbounded scale: $path");
          }
          if ($isWideOrGeneratedScale) {
            self::assertFalse($data['upscale'], "Style would upscale: $path");
          }
        }
      }
    }
  }

  public function testResponsiveStyleDependenciesExist(): void {
    $root = OS2UOL_TEST_ROOT;
    foreach (glob("$root/config/sync/responsive_image.styles.*.yml") as $path) {
      $config = Yaml::parseFile($path);
      foreach ($config['dependencies']['config'] ?? [] as $dependency) {
        self::assertTrue(file_exists("$root/config/sync/$dependency.yml"), "Missing dependency $dependency in $path");
      }
      foreach ($config['image_style_mappings'] as $mapping) {
        if ($mapping['image_mapping_type'] === 'image_style') {
          self::assertTrue(file_exists("$root/config/sync/image.style.{$mapping['image_mapping']}.yml"), "Missing mapped style in $path");
        }
      }
    }
  }

  public function testGeneratorsStayBoundedAndApplyDensityOnce(): void {
    $root = OS2UOL_TEST_ROOT;
    foreach (glob("$root/webroot/modules/custom/os2uol_transform_plugins/src/Plugin/StyleGroup/*.php") as $path) {
      if (str_ends_with($path, '/BoundedStyleGroupBase.php')) {
        continue;
      }
      $class = 'Drupal\\os2uol_transform_plugins\\Plugin\\StyleGroup\\' . basename($path, '.php');
      $plugin = new $class([], 'test', []);
      foreach (['lighthouse', 'xxs', 'xs', 'sm', 'md', 'lg', 'xl'] as $breakpoint) {
        foreach ([1, 2] as $multiplier) {
          $crop = $plugin->getCrop($breakpoint, 4096 * $multiplier, $multiplier);
          self::assertTrue($crop['width'] <= 1920 && ($crop['height'] ?? 0) <= 1080, "Unbounded generator: $class");
        }
      }
    }
    $hero = new Drupal\os2uol_transform_plugins\Plugin\StyleGroup\Hero([], 'hero', []);
    self::assertTrue($hero->getCrop('xs', 1534, 2)['width'] === 1534, 'Pixel-density multiplier applied twice.');
  }

  public function testUploadLimitsRetainTheirOriginalMinimums(): void {
    $root = OS2UOL_TEST_ROOT;
    $expected_minimums = [
      'block_content.appetizer.field_appetizer_image' => '960x600',
      'block_content.hero.field_image_media' => '1920x1080',
      'block_content.image.field_image_media' => '1920x1080',
      'block_content.image_with_link.field_image_media' => '1920x1080',
      'block_content.slideshow.field_slideshow_images' => '1920x1080',
      'node.course.field_image' => '1584x700',
      'node.exercise.field_image' => '1584x700',
      'node.internship.field_image' => '1584x700',
      'node.junior_apprenticeship.field_image' => '1584x700',
      'node.news.field_image' => '1584x700',
      'node.page.field_list_media' => '390x292',
      'paragraph.basic_hero.field_background_image' => '1920x1080',
      'paragraph.video.field_video_thumbnail' => '768x432',
      'user.user.field_image' => '1000x550',
    ];
    foreach (glob("$root/config/sync/field.field.*.yml") as $path) {
      $field = Yaml::parseFile($path);
      if (($field['field_type'] ?? '') === 'image') {
        self::assertTrue($field['settings']['min_resolution'] === ($expected_minimums[$field['id']] ?? ''), "Original minimum dimensions changed: $path");
        self::assertTrue(!empty($field['settings']['max_resolution']) && !empty($field['settings']['max_filesize']), "Unbounded image upload: $path");
        $expected_filesize = in_array($field['id'], ['user.user.field_image', 'user.user.field_logo'], TRUE) ? '8 MB' : '10 MB';
        self::assertSame($expected_filesize, $field['settings']['max_filesize'], "Unexpected image upload size limit: $path");
        $expected_resolution = $field['id'] === 'node.course_educators.field_image' ? '1584x700' : '1920x1920';
        self::assertTrue($field['settings']['max_resolution'] === $expected_resolution, "Unexpected upload dimensions: $path");
      }
    }
  }

}
