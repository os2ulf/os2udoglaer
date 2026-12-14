<?php

declare(strict_types=1);

namespace Drupal\Tests\os2uol_image\Integration;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileStorage;
use Drupal\os2uol_image\Drush\Commands\ImageResizeCommands;
use Drupal\os2uol_image\ImageMetadataUpdater;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

/**
 * Exercises the real DDEV Drupal application with disposable transactional data.
 *
 * These are application integration tests, not Drupal KernelTestBase tests.
 * The local application must be installed with its normal project configuration.
 */
final class ImageResizeCommandTest extends TestCase {

  private static ?DrupalKernel $kernel = NULL;
  private static string $originalWorkingDirectory;
  private Connection $database;
  private ?Transaction $transaction = NULL;
  private EntityTypeManagerInterface $manager;
  private FileStorage $fileStorage;
  private string $directory;
  private ?string $path = NULL;
  private \ReflectionProperty $handlersProperty;
  private array $originalHandlers;
  private array $files = [];

  public static function setUpBeforeClass(): void {
    if (getenv('IS_DDEV_PROJECT') !== 'true') {
      self::markTestSkipped('Integration tests require the local DDEV application.');
    }
    self::$originalWorkingDirectory = getcwd();
    chdir(OS2UOL_TEST_ROOT . '/webroot');
    $loader = require OS2UOL_TEST_ROOT . '/vendor/autoload.php';
    $request = Request::create('https://os2udoglaer.test/');
    try {
      self::$kernel = DrupalKernel::createFromRequest($request, $loader, 'prod', FALSE, OS2UOL_TEST_ROOT . '/webroot');
      self::$kernel->boot();
      self::$kernel->preHandle($request);
    }
    finally {
      // Drupal's environment bootstrap installs handlers. Return control of
      // error/exception reporting to PHPUnit after the application has booted.
      restore_error_handler();
      restore_exception_handler();
    }
  }

  public static function tearDownAfterClass(): void {
    if (self::$kernel) {
      self::$kernel->shutdown();
      self::$kernel = NULL;
    }
    if (isset(self::$originalWorkingDirectory)) {
      chdir(self::$originalWorkingDirectory);
    }
  }

  protected function setUp(): void {
    parent::setUp();
    $this->database = Drupal::database();
    $this->transaction = $this->database->startTransaction();
    $this->manager = Drupal::entityTypeManager();
    $this->fileStorage = $this->manager->getStorage('file');
    $this->directory = 'public://os2uol-image-verification-' . bin2hex(random_bytes(6));
    $this->handlersProperty = new \ReflectionProperty($this->manager, 'handlers');
    $this->originalHandlers = $this->handlersProperty->getValue($this->manager);
    self::assertTrue(Drupal::service('file_system')->mkdir($this->directory), 'Cannot create disposable fixture directory.');
    $this->path = Drupal::service('file_system')->realpath($this->directory);
    foreach (['landscape' => [3000, 2000], 'portrait' => [2000, 3000], 'rollback' => [3000, 2000]] as $name => [$width, $height]) {
      $image = imagecreatetruecolor($width, $height);
      imagefill($image, 0, 0, imagecolorallocate($image, 50, 100, 150));
      imagepng($image, "$this->path/$name.png", 1);
      imagedestroy($image);
      chmod("$this->path/$name.png", 0644);
      $file = File::create(['uri' => "$this->directory/$name.png", 'filename' => "$name.png", 'filemime' => 'image/png', 'status' => 1, 'uid' => 1]);
      $file->save();
      $this->files[$name] = $file;
    }

    // Dedicated image field tables do not use database foreign keys. Disposable
    // rows allow testing all translations/revisions without creating content or
    // invoking content hooks and notifications. The outer transaction removes
    // every row when this script finishes, including on failure.
    $query = $this->database->select('node_field_data', 'n');
    $query->addExpression('MAX(nid)');
    $entity_id = (int) $query->execute()->fetchField() + 100000;
    foreach (['landscape', 'rollback'] as $index => $name) {
      $entity_id++;
      $row = ['bundle' => 'course', 'deleted' => 0, 'entity_id' => $entity_id, 'revision_id' => $entity_id, 'langcode' => 'da', 'delta' => 0, 'field_image_target_id' => $this->files[$name]->id(), 'field_image_alt' => 'Preserved alternative text', 'field_image_width' => 3000, 'field_image_height' => 2000];
      $this->database->insert('node__field_image')->fields($row)->execute();
      $this->database->insert('node_revision__field_image')->fields($row)->execute();
      $row['revision_id']++;
      $this->database->insert('node_revision__field_image')->fields($row)->execute();
    }
    // Only an old hero revision references the portrait, so its stricter minimum
    // must still protect the original even though no current hero references it.
    $hero_storage = $this->manager->getStorage('block_content');
    $hero_mapping = $hero_storage->getTableMapping();
    $hero_table = $hero_mapping->getDedicatedRevisionTableName(Drupal::service('entity_field.manager')->getFieldStorageDefinitions('block_content')['field_image_media']);
    $hero_columns = $hero_mapping->getColumnNames('field_image_media');
    $this->database->insert($hero_table)->fields(['bundle' => 'hero', 'deleted' => 0, 'entity_id' => $entity_id + 100, 'revision_id' => $entity_id + 100, 'langcode' => 'da', 'delta' => 0, $hero_columns['target_id'] => $this->files['portrait']->id(), $hero_columns['width'] => 2000, $hero_columns['height'] => 3000])->execute();
    $crop = $this->manager->getStorage('crop')->create(['type' => 'focal_point', 'entity_id' => $this->files['landscape']->id(), 'entity_type' => 'file', 'uri' => $this->files['landscape']->getFileUri(), 'x' => 1500, 'y' => 1000, 'width' => 0, 'height' => 0]);
    $crop->save();
    $crop->setNewRevision(TRUE);
    $crop->save();
  }

  public function testPreviewDoesNotChangeTheOriginal(): void {
    $before = hash_file('sha256', "$this->path/landscape.png");
    [$status, $message] = $this->runCommand(['after' => (int) $this->files['landscape']->id() - 1]);
    self::assertTrue($status === 0 && str_contains($message, 'would resize 1'), 'Preview did not report the candidate.');
    self::assertTrue(hash_file('sha256', "$this->path/landscape.png") === $before, 'Preview modified an original.');
  }

  public function testOneInvocationContinuesPastFiftyRecords(): void {
    // Start after the shared fixtures to isolate this scan from existing files.
    $after = (int) $this->files['rollback']->id();
    $small = imagecreatetruecolor(1, 1);
    for ($i = 1; $i <= 51; $i++) {
      $name = "batch-$i.png";
      if ($i === 51) {
        copy("$this->path/landscape.png", "$this->path/$name");
      }
      else {
        imagepng($small, "$this->path/$name");
      }
      File::create(['uri' => "$this->directory/$name", 'filename' => $name, 'filemime' => 'image/png', 'status' => 1, 'uid' => 1])->save();
    }

    [$status, $message] = $this->runCommand(['after' => $after, 'limit' => 0]);
    self::assertSame(0, $status);
    self::assertStringContainsString('batch-51.png', $message);
    self::assertStringContainsString('Inspected 51; would resize 1;', $message);
    self::assertStringNotContainsString('--after', $message);
  }

  public function testApplyUpdatesImageFieldsRevisionsFocalPointsAndFileSize(): void {
    [$status, $message] = $this->runCommand(['after' => (int) $this->files['landscape']->id() - 1, 'apply' => TRUE]);
    self::assertTrue($status === 0 && str_contains($message, 'resized 1'), 'Apply failed: ' . $message);
    $new = getimagesize("$this->path/landscape.png");
    self::assertTrue($new[0] === 1620 && $new[1] === 1080, 'Incorrect replacement image dimensions.');
    self::assertSame([], glob("$this->path/.os2uol-*"), 'A completed resize must release its scratch files.');
    foreach (['node__field_image', 'node_revision__field_image'] as $table) {
      foreach ($this->database->select($table, 'i')->fields('i')->condition('field_image_target_id', $this->files['landscape']->id())->execute() as $row) {
        self::assertTrue((int) $row->field_image_width === 1620 && (int) $row->field_image_height === 1080, 'Image metadata was not updated in ' . $table);
        self::assertTrue($row->field_image_alt === 'Preserved alternative text', 'Alternative text changed.');
      }
    }
    foreach ($this->manager->getStorage('crop')->getTableMapping()->getAllFieldTableNames('uri') as $table) {
      foreach ($this->database->select($table, 'c')->fields('c', ['x', 'y'])->condition('uri', $this->files['landscape']->getFileUri())->execute() as $row) {
        self::assertTrue((int) $row->x === 810 && (int) $row->y === 540, 'Historical/current focal-point coordinates were not scaled.');
      }
    }
    $this->fileStorage->resetCache([$this->files['landscape']->id()]);
    $saved_file = $this->fileStorage->load($this->files['landscape']->id());
    self::assertTrue((int) $saved_file->getSize() === filesize("$this->path/landscape.png"), 'Managed filesize was not updated.');
    self::assertTrue($saved_file->getFileUri() === $this->files['landscape']->getFileUri(), 'Original URI changed.');
  }

  public function testHistoricalMinimumRaisesTheResizeTarget(): void {
    $minimums = (new ImageMetadataUpdater())->getMinimumDimensions($this->files['portrait']);
    self::assertSame('1920x1080', $minimums['block_content.hero.field_image_media'] ?? NULL);
    $options = ['after' => (int) $this->files['portrait']->id() - 1];
    [$status, $preview] = $this->runCommand($options);
    self::assertSame(0, $status);
    self::assertStringContainsString('2000x3000 -> 1920x2880', $preview);
    [$status, $report] = $this->runCommand($options + ['apply' => TRUE]);
    self::assertSame(0, $status);
    self::assertStringContainsString('resized 1;', $report);
    $path = "$this->path/portrait.png";
    self::assertSame([1920, 2880], array_slice(getimagesize($path), 0, 2));
    $hash = hash_file('sha256', $path);
    [$status, $report] = $this->runCommand($options + ['apply' => TRUE]);
    self::assertSame(0, $status);
    self::assertStringContainsString('resized 0; kept for field minimums 1;', $report);
    self::assertSame($hash, hash_file('sha256', $path));
  }

  public function testSmallAnimatedGifOverHeightLimitIsResized(): void {
    foreach (['red' => 0xff0000, 'blue' => 0x0000ff] as $name => $color) {
      $frame = imagecreatetruecolor(180, 1800);
      imagefill($frame, 0, 0, $color);
      imagegif($frame, "$this->path/$name.gif");
    }
    $path = "$this->path/animated.gif";
    (new Process(['gifsicle', '--loopcount=3', '--delay=7', "$this->path/red.gif", '--delay=12', "$this->path/blue.gif", '-o', $path]))->mustRun();
    $file = File::create(['uri' => "$this->directory/animated.gif", 'filename' => 'animated.gif', 'filemime' => 'image/gif', 'status' => 1, 'uid' => 1]);
    $file->save();
    self::assertLessThan(10 * 1024 * 1024, filesize($path));
    [$status, $report] = $this->runCommand(['after' => (int) $file->id() - 1, 'apply' => TRUE]);
    self::assertSame(0, $status);
    self::assertStringContainsString('resized 1;', $report);
    self::assertSame([108, 1080], array_slice(getimagesize($path), 0, 2));
    $info = (new Process(['gifsicle', '--info', $path]))->mustRun()->getOutput();
    foreach (['2 images', 'loop count 3', 'delay 0.07s', 'delay 0.12s'] as $expected) {
      self::assertStringContainsString($expected, $info);
    }
  }

  public function testLargeFileWithinDisplayBoxIsResized(): void {
    $path = "$this->path/large.jpg";
    imagejpeg(imagecreatetruecolor(400, 300), $path);
    // Legal JPEG application segments make this a byte-only candidate.
    $jpeg = file_get_contents($path);
    $segment = "\xff\xef" . pack('n', 65535) . str_repeat('x', 65533);
    file_put_contents($path, substr($jpeg, 0, 2) . str_repeat($segment, 176) . substr($jpeg, 2));
    $file = File::create(['uri' => "$this->directory/large.jpg", 'filename' => 'large.jpg', 'filemime' => 'image/jpeg', 'status' => 1, 'uid' => 1]);
    $file->save();
    $options = ['after' => (int) $file->id() - 1];
    [$status, $report] = $this->runCommand($options);
    self::assertSame(0, $status);
    self::assertStringContainsString('would resize 1;', $report);
    self::assertSame([400, 300], array_slice(getimagesize($path), 0, 2));
    [$status, $report] = $this->runCommand($options + ['apply' => TRUE]);
    self::assertSame(0, $status);
    self::assertStringContainsString('resized 1;', $report);
    self::assertLessThan(400, getimagesize($path)[0]);
    self::assertLessThan(10 * 1024 * 1024, filesize($path));
  }

  public function testFailureRestoresOriginalBytesPermissionsAndMetadata(): void {
    // Simulate file-entity persistence failing after replacing the physical file
    // and updating image metadata. The real DB transaction must roll back and
    // restore the same original inode through its temporary hard link.
    $failing_storage = new class($this->fileStorage) extends FileStorage {

      public function __construct(private FileStorage $delegate) {}

      public function getQuery($conjunction = 'AND') {
        return $this->delegate->getQuery($conjunction);
      }

      public function getTableMapping(?array $storage_definitions = NULL) {
        return $this->delegate->getTableMapping($storage_definitions);
      }

      public function loadMultiple(?array $ids = NULL) {
        return $this->delegate->loadMultiple($ids);
      }

      public function resetCache(?array $ids = NULL) {
        $this->delegate->resetCache($ids);
      }

      public function save(EntityInterface $entity) {
        throw new \RuntimeException('Simulated file metadata persistence failure.');
      }

    };
    $handlers = $this->handlersProperty->getValue($this->manager);
    $handlers['storage']['file'] = $failing_storage;
    $this->handlersProperty->setValue($this->manager, $handlers);
    $inode = fileinode("$this->path/rollback.png");
    $before = hash_file('sha256', "$this->path/rollback.png");
    [$status] = $this->runCommand(['after' => (int) $this->files['rollback']->id() - 1, 'apply' => TRUE]);
    self::assertTrue($status === 1 && hash_file('sha256', "$this->path/rollback.png") === $before, 'Failed metadata update did not restore original bytes.');
    clearstatcache(TRUE, "$this->path/rollback.png");
    self::assertSame($inode, fileinode("$this->path/rollback.png"), 'Rollback must restore the original inode.');
    self::assertTrue((fileperms("$this->path/rollback.png") & 0777) === 0644, 'Failed metadata update changed original file permissions.');
    $width = $this->database->select('node__field_image', 'i')->fields('i', ['field_image_width'])->condition('field_image_target_id', $this->files['rollback']->id())->execute()->fetchField();
    self::assertTrue((int) $width === 3000, 'Failed metadata update did not roll back image dimensions.');
    self::assertTrue(!glob("$this->path/.os2uol-*"), 'Temporary or recovery files were not cleaned up.');
    $this->handlersProperty->setValue($this->manager, $this->originalHandlers);
  }

  public function testExistingRollbackLinkIsPreserved(): void {
    $id = (int) $this->files['landscape']->id();
    $path = "$this->path/landscape.png";
    $link = "$this->path/.os2uol-original-$id";
    self::assertTrue(link($path, $link));
    $before = hash_file('sha256', $path);
    // An interrupted earlier run owns this link.
    [$status] = $this->runCommand(['after' => $id - 1, 'apply' => TRUE]);
    self::assertSame(1, $status);
    self::assertSame($before, hash_file('sha256', $path));
    self::assertSame(fileinode($path), fileinode($link));
    self::assertSame([$link], glob("$this->path/.os2uol-*"));
  }

  public function testUploadValidatorChecksTheMinimumAfterResizing(): void {
    // A hero field requires the full bounding box after proportional resizing.
    foreach (['accepted' => [3200, 1800], 'landscape' => [3000, 2000], 'portrait' => [2000, 3000]] as $name => [$width, $height]) {
      $image = imagecreatetruecolor($width, $height);
      imagepng($image, "$this->path/upload-$name.png");
      imagedestroy($image);
      $file = File::create(['uri' => "$this->directory/upload-$name.png", 'filename' => "upload-$name.png", 'filemime' => 'image/png']);
      $violations = Drupal::service('file.validator')->validate($file, ['FileImageDimensions' => ['maxDimensions' => '1920x1080', 'minDimensions' => '1920x1080']]);
      self::assertTrue(count($violations) === ($name === 'accepted' ? 0 : 1), 'Unexpected upload validation result for ' . $name);
    }
  }

  protected function tearDown(): void {
    try {
      if (isset($this->handlersProperty, $this->originalHandlers)) {
        $this->handlersProperty->setValue($this->manager, $this->originalHandlers);
      }
      if ($this->transaction) {
        $this->transaction->rollBack();
        $this->transaction = NULL;
      }
      if (isset($this->fileStorage)) {
        $this->fileStorage->resetCache();
      }
      if ($this->path) {
        foreach (array_merge(glob($this->path . '/*'), glob($this->path . '/.os2uol-*')) as $file) {
          unlink($file);
        }
        rmdir($this->path);
      }
    }
    finally {
      parent::tearDown();
    }
  }

  private function runCommand(array $options): array {
    $command = new ImageResizeCommands();
    $output = new BufferedOutput();
    $input = new ArrayInput([]);
    // Supply real console IO without requiring Drush's CLI preflight bootstrap.
    $command->restoreState($input, $output, new SymfonyStyle($input, $output));
    $logger = new DrushLoggerManager();
    $logger->add('test', new \Psr\Log\NullLogger());
    $command->setLogger($logger);
    $status = $command->resize($options + ['apply' => FALSE, 'max-width' => 1920, 'max-height' => 1080, 'limit' => 1, 'after' => 0]);
    return [$status, $output->fetch()];
  }

}
