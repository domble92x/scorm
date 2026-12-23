<?php

declare(strict_types=1);

namespace Drupal\scorm_player;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\file\FileReferenceResolver;
use Psr\Log\LoggerInterface;

/**
 * Checks, unpacks and removes SCORM packages.
 *
 * Packages are unpacked below private://, so the web server never delivers or
 * executes their content itself.
 */
class PackageManager {

  /**
   * Directory for the unpacked packages.
   */
  public const string DIRECTORY = 'private://scorm_player';

  /**
   * Largest imsmanifest.xml that is read, in bytes.
   */
  private const int MAX_MANIFEST_SIZE = 5 * 1024 * 1024;

  /**
   * File types that have no place in a course.
   *
   * PHP is also refused in front of another extension (evil.php.txt), because
   * some web servers would execute that.
   */
  private const string FORBIDDEN_FILES = '/\.(php\d?|phtml|pht|phar)(\.|$)|\.(phps|inc|pl|py|rb|cgi|fcgi|asp|aspx|ashx|jsp|jspx|shtml|sh|bash|bat|cmd|ps1|exe|com|dll|msi|scr|htaccess|htpasswd)$/i';

  /**
   * Files that operating systems add to archives.
   */
  private const string IGNORED_FILES = '#^__MACOSX/|(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$#i';

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly LockBackendInterface $lock,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileReferenceResolver $referenceResolver,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly ManifestParser $manifestParser,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Returns what is known about an unpacked package.
   *
   * @return array|null
   *   The result of ManifestParser::parse() plus the "directory", or NULL if
   *   the file is not unpacked.
   */
  public function getPackage(FileInterface $file): ?array {
    $package = $this->store()->get((string) $file->id());
    return $package && is_dir($package['directory']) ? $package : NULL;
  }

  /**
   * Checks a package without unpacking it.
   *
   * @throws \Drupal\scorm_player\InvalidPackageException
   */
  public function validate(FileInterface $file): void {
    $zip = $this->open($file);
    try {
      $this->inspect($zip);
    }
    finally {
      $zip->close();
    }
  }

  /**
   * Checks and unpacks a package, unless that has been done before.
   *
   * @throws \Drupal\scorm_player\InvalidPackageException
   */
  public function extract(FileInterface $file): void {
    if ($this->getPackage($file)) {
      return;
    }
    $lock_name = 'scorm_player:' . $file->id();
    if (!$this->lock->acquire($lock_name, 300)) {
      // Another request is unpacking the same file right now.
      return;
    }

    $directory = self::DIRECTORY . '/' . $file->id() . '-' . Crypt::randomBytesBase64(9);
    $complete = FALSE;
    try {
      $zip = $this->open($file);
      try {
        [$entries, $manifest] = $this->inspect($zip);
        $this->write($zip, $entries, $directory);
      }
      finally {
        $zip->close();
      }
      $this->store()->set((string) $file->id(), ['directory' => $directory] + $manifest);
      $complete = TRUE;
    }
    finally {
      if (!$complete) {
        $this->deleteDirectory($directory);
      }
      $this->lock->release($lock_name);
    }
    $this->cacheTagsInvalidator->invalidateTags($file->getCacheTagsToInvalidate());
  }

  /**
   * Returns the URI of a file inside an unpacked package.
   */
  public function getContentUri(FileInterface $file, string $path): ?string {
    $package = $this->getPackage($file);
    $path = ManifestParser::normalizePath($path);
    if (!$package || $path === NULL) {
      return NULL;
    }
    $uri = $package['directory'] . '/' . $path;
    return is_file($uri) ? $uri : NULL;
  }

  /**
   * Removes the unpacked copy of a package.
   */
  public function delete(int|string $file_id): void {
    $package = $this->store()->get((string) $file_id);
    if ($package) {
      $this->store()->delete((string) $file_id);
      $this->deleteDirectory($package['directory']);
    }
  }

  /**
   * Removes the unpacked copies that no content refers to anymore.
   *
   * Older revisions count as content, because they can be restored.
   */
  public function deleteUnused(): void {
    $storage = $this->entityTypeManager->getStorage('file');
    foreach (array_keys($this->store()->getAll()) as $file_id) {
      $file = $storage->load($file_id);
      if (!$file instanceof FileInterface || !$this->referenceResolver->getReferences($file)->valid()) {
        $this->delete($file_id);
      }
    }
  }

  /**
   * Removes all unpacked copies.
   */
  public function deleteAll(): void {
    $this->store()->deleteAll();
    $this->deleteDirectory(self::DIRECTORY);
  }

  /**
   * Opens the archive.
   */
  private function open(FileInterface $file): \ZipArchive {
    $path = $this->fileSystem->realpath($file->getFileUri());
    $zip = new \ZipArchive();
    if (!$path || $zip->open($path, \ZipArchive::RDONLY) !== TRUE) {
      throw new InvalidPackageException(new TranslatableMarkup('The file is not a readable ZIP archive.'));
    }
    return $zip;
  }

  /**
   * Checks the content of an archive.
   *
   * @return array{array<int, string>, array}
   *   The paths of the files to unpack, keyed by their index in the archive,
   *   and the parsed manifest.
   */
  private function inspect(\ZipArchive $zip): array {
    $max_files = $this->getSetting('max_files');
    if ($zip->numFiles > $max_files) {
      throw new InvalidPackageException(new TranslatableMarkup('The package contains more than @count files.', ['@count' => $max_files]));
    }

    $entries = [];
    $size = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
      $stat = $zip->statIndex($index);
      $name = $stat ? $stat['name'] : '';
      $path = ManifestParser::normalizePath($name);
      if ($path === NULL || $this->isSymbolicLink($zip, $index)) {
        throw new InvalidPackageException(new TranslatableMarkup('The package contains the unsafe path %path.', ['%path' => $name]));
      }
      if (str_ends_with(str_replace('\\', '/', $name), '/') || preg_match(self::IGNORED_FILES, $path)) {
        continue;
      }
      if (preg_match(self::FORBIDDEN_FILES, basename($path))) {
        throw new InvalidPackageException(new TranslatableMarkup('The package contains the file %path. This file type is not allowed.', ['%path' => $path]));
      }
      if ($stat['encryption_method'] !== \ZipArchive::EM_NONE) {
        throw new InvalidPackageException(new TranslatableMarkup('The package is protected with a password.'));
      }
      $entries[$index] = $path;
      $size += $stat['size'];
    }
    // The archive could lie about the size, so write() counts again.
    $this->checkSize($size);

    $manifest_index = array_search('imsmanifest.xml', $entries, TRUE);
    if ($manifest_index === FALSE) {
      throw new InvalidPackageException(new TranslatableMarkup('The file imsmanifest.xml is missing at the top level of the package. Zip the content of the course folder, not the folder itself.'));
    }
    $stream = $zip->getStreamIndex($manifest_index);
    $xml = $stream ? (string) stream_get_contents($stream, self::MAX_MANIFEST_SIZE + 1) : '';
    if (strlen($xml) > self::MAX_MANIFEST_SIZE) {
      throw new InvalidPackageException(new TranslatableMarkup('The file imsmanifest.xml is too large.'));
    }
    return [$entries, $this->manifestParser->parse($xml, $entries)];
  }

  /**
   * Writes the files of an archive to a new directory.
   */
  private function write(\ZipArchive $zip, array $entries, string $directory): void {
    if (!$this->streamWrapperManager->isValidScheme('private')) {
      throw new InvalidPackageException(new TranslatableMarkup('The private file directory is not configured.'));
    }
    $size = 0;
    foreach ($entries as $index => $path) {
      $uri = $directory . '/' . $path;
      $parent = dirname($uri);
      // This fails if the archive also has a file with the name of a directory.
      if (!is_dir($parent) && !@$this->fileSystem->mkdir($parent, NULL, TRUE)) {
        throw $this->writeError($path);
      }
      // Mode "x" fails for existing files, so entries cannot replace others.
      $source = $zip->getStreamIndex($index);
      $target = $source ? @fopen($uri, 'x') : FALSE;
      if (!$target) {
        throw $this->writeError($path);
      }
      try {
        while (!feof($source)) {
          $data = fread($source, 1024 * 1024);
          if ($data === FALSE || fwrite($target, $data) !== strlen($data)) {
            throw $this->writeError($path);
          }
          $size += strlen($data);
          $this->checkSize($size);
        }
      }
      finally {
        fclose($source);
        fclose($target);
      }
      $this->fileSystem->chmod($uri);
    }
  }

  /**
   * Checks whether an entry is a symbolic link created on a Unix system.
   */
  private function isSymbolicLink(\ZipArchive $zip, int $index): bool {
    return $zip->getExternalAttributesIndex($index, $system, $attributes)
      && $system === \ZipArchive::OPSYS_UNIX
      && (($attributes >> 16) & 0170000) === 0120000;
  }

  /**
   * Throws an exception if the unpacked files are too large.
   */
  private function checkSize(int $size): void {
    $max_size = $this->getSetting('max_size_mb');
    if ($size > $max_size * 1024 * 1024) {
      throw new InvalidPackageException(new TranslatableMarkup('The unpacked package is larger than @size MB.', ['@size' => $max_size]));
    }
  }

  /**
   * Creates the exception for files that cannot be unpacked.
   */
  private function writeError(string $path): InvalidPackageException {
    return new InvalidPackageException(new TranslatableMarkup('The file %path could not be unpacked.', ['%path' => $path]));
  }

  /**
   * Removes a directory with everything in it.
   */
  private function deleteDirectory(string $directory): void {
    try {
      if ($this->streamWrapperManager->isValidUri($directory) && is_dir($directory)) {
        $this->fileSystem->deleteRecursive($directory);
      }
    }
    catch (FileException $e) {
      $this->logger->error('Could not delete %directory: @message', [
        '%directory' => $directory,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Returns a limit from the configuration.
   */
  private function getSetting(string $name): int {
    return (int) $this->configFactory->get('scorm_player.settings')->get($name);
  }

  /**
   * Returns the storage for the package data, keyed by file ID.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('scorm_player');
  }

}
