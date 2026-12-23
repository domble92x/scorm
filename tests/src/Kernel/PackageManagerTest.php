<?php

declare(strict_types=1);

namespace Drupal\Tests\scorm_player\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\scorm_player\InvalidPackageException;
use Drupal\scorm_player\PackageManager;
use Drupal\Tests\scorm_player\Traits\ScormPackageTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Tests checking, unpacking and removing packages.
 */
#[CoversClass(PackageManager::class)]
#[Group('scorm_player')]
#[RunTestsInSeparateProcesses]
class PackageManagerTest extends KernelTestBase {

  use ScormPackageTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field', 'file', 'scorm_player', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['scorm_player']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    // ZipArchive cannot read the virtual file system of kernel tests.
    $this->siteDirectory = sys_get_temp_dir() . '/' . $this->randomMachineName();
    mkdir($this->siteDirectory . '/files', 0777, TRUE);
    mkdir($this->siteDirectory . '/private');
    $this->setSetting('file_public_path', $this->siteDirectory . '/files');
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->siteDirectory);
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->setDefinition('stream_wrapper.private', (new Definition(PrivateStream::class))->addTag('stream_wrapper', ['scheme' => 'private']));
  }

  /**
   * Creates a file entity for an archive.
   */
  private function createPackage(array $files): FileInterface {
    $path = $this->siteDirectory . '/files/' . $this->randomMachineName() . '.scorm';
    $this->createZip($path, $files);
    $file = File::create(['uri' => 'public://' . basename($path), 'filename' => basename($path)]);
    $file->save();
    return $file;
  }

  /**
   * Returns the package manager.
   */
  private function manager(): PackageManager {
    return $this->container->get(PackageManager::class);
  }

  /**
   * Asserts that a package is refused and leaves nothing behind.
   */
  private function assertRefused(FileInterface $file, string $reason): void {
    try {
      $this->manager()->extract($file);
      $this->fail('The package was accepted. Expected: ' . $reason);
    }
    catch (InvalidPackageException $e) {
      $this->assertStringContainsString($reason, strip_tags((string) $e->reason));
    }
    $this->assertNull($this->manager()->getPackage($file));
    $this->assertSame([], glob($this->siteDirectory . '/private/scorm_player/*'));
  }

  /**
   * Tests a valid package, including names from Windows tools.
   */
  public function testExtractAndDelete(): void {
    $file = $this->createPackage([
      'imsmanifest.xml' => $this->manifest(),
      'index.html' => 'Hello',
      'js\\lang.pl.js' => 'x',
      '__MACOSX/._index.html' => 'x',
      '.DS_Store' => 'x',
    ]);
    $this->manager()->extract($file);
    $package = $this->manager()->getPackage($file);
    $this->assertSame('1.2', $package['version']);
    $this->assertSame('Hello', file_get_contents($this->manager()->getContentUri($file, 'index.html')));
    $this->assertNotNull($this->manager()->getContentUri($file, 'js/lang.pl.js'));
    $this->assertNull($this->manager()->getContentUri($file, '.DS_Store'));
    $this->assertNull($this->manager()->getContentUri($file, '__MACOSX/._index.html'));
    $this->assertNull($this->manager()->getContentUri($file, '../../../files/' . $file->getFilename()));
    $this->assertNull($this->manager()->getContentUri($file, 'js'));

    $file->delete();
    $this->assertDirectoryDoesNotExist($package['directory']);
  }

  /**
   * Tests that cron removes packages without references.
   */
  public function testDeleteUnused(): void {
    $file = $this->createPackage(['imsmanifest.xml' => $this->manifest(), 'index.html' => 'Hello']);
    $this->manager()->extract($file);
    $directory = $this->manager()->getPackage($file)['directory'];
    $this->manager()->deleteUnused();
    $this->assertDirectoryDoesNotExist($directory);
    $this->assertNull($this->manager()->getPackage($file));
    $this->assertFileExists($file->getFileUri());
  }

  /**
   * Tests packages with dangerous or missing content.
   */
  public function testRefused(): void {
    $valid = ['imsmanifest.xml' => $this->manifest(), 'index.html' => 'Hello'];

    foreach (['../evil.html', 'a/../../evil.html', '..\\evil.html', '/evil.html', 'C:\\evil.html'] as $name) {
      $this->assertRefused($this->createPackage($valid + [$name => 'x']), 'unsafe path');
    }
    foreach (['evil.php', 'a/evil.PHP7', 'evil.php.txt', 'evil.phtml', 'evil.phar', '.htaccess', 'evil.sh', 'evil.exe'] as $name) {
      $this->assertRefused($this->createPackage($valid + [$name => 'x']), 'not allowed');
    }
    $this->assertRefused($this->createPackage(['index.html' => 'x']), 'imsmanifest.xml is missing');
    $this->assertRefused($this->createPackage(['course/imsmanifest.xml' => $this->manifest()]), 'imsmanifest.xml is missing');
    $this->assertRefused($this->createPackage(['imsmanifest.xml' => $this->manifest()]), 'start file');
    // A directory cannot replace a file of the same name.
    $this->assertRefused($this->createPackage($valid + ['a' => 'x', 'a/b' => 'x']), 'could not be unpacked');

    $file = $this->createPackage($valid);
    file_put_contents($file->getFileUri(), 'no archive');
    $this->assertRefused($file, 'not a readable ZIP');
  }

  /**
   * Tests symbolic links and passwords.
   */
  public function testSpecialEntries(): void {
    $valid = [
      'imsmanifest.xml' => $this->manifest(),
      'index.html' => 'Hello',
      'link' => '/etc/passwd',
    ];

    $file = $this->createPackage($valid);
    $zip = new \ZipArchive();
    $zip->open($this->container->get('file_system')->realpath($file->getFileUri()));
    $zip->setExternalAttributesName('link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
    $zip->close();
    $this->assertRefused($file, 'unsafe path');

    $file = $this->createPackage($valid);
    $zip->open($this->container->get('file_system')->realpath($file->getFileUri()));
    $zip->setEncryptionName('index.html', \ZipArchive::EM_AES_256, 'secret');
    $zip->close();
    $this->assertRefused($file, 'password');
  }

  /**
   * Tests the limits, also with an archive that lies about its size.
   */
  public function testLimits(): void {
    $this->config('scorm_player.settings')->set('max_size_mb', 1)->save();
    $size = 3 * 1024 * 1024;
    $files = ['imsmanifest.xml' => $this->manifest(), 'index.html' => 'Hello', 'bomb.txt' => str_repeat('0', $size)];
    $file = $this->createPackage($files);
    $this->assertRefused($file, 'larger than 1 MB');

    $uri = $file->getFileUri();
    file_put_contents($uri, str_replace(pack('V', $size), pack('V', 10), file_get_contents($uri)));
    try {
      $this->manager()->extract($file);
    }
    catch (InvalidPackageException) {
    }
    $bytes = 0;
    foreach (glob($this->siteDirectory . '/private/scorm_player/*/*') as $path) {
      $bytes += filesize($path);
    }
    $this->assertLessThan(1024 * 1024, $bytes);

    $this->config('scorm_player.settings')->set('max_files', 2)->save();
    $this->assertRefused($this->createPackage($files), 'more than 2 files');
  }

}
