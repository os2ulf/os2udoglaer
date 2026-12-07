<?php

declare(strict_types=1);

/**
 * @file
 * Autoloads the module's PHPUnit suites without booting the Drupal application.
 */

define('OS2UOL_TEST_ROOT', dirname(__DIR__, 5));
$loader = require OS2UOL_TEST_ROOT . '/vendor/autoload.php';
foreach ([
  'Core' => '/webroot/core/lib/Drupal/Core',
  'Component' => '/webroot/core/lib/Drupal/Component',
  'image' => '/webroot/core/modules/image/src',
  'image_style_generator' => '/webroot/modules/contrib/image_style_generator/src',
  'os2uol_image' => '/webroot/modules/custom/os2uol_image/src',
  'os2uol_transform_plugins' => '/webroot/modules/custom/os2uol_transform_plugins/src',
] as $namespace => $path) {
  $loader->addPsr4("Drupal\\$namespace\\", OS2UOL_TEST_ROOT . $path);
}
