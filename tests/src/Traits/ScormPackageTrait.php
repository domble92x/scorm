<?php

declare(strict_types=1);

namespace Drupal\Tests\scorm_player\Traits;

/**
 * Creates SCORM packages for tests.
 */
trait ScormPackageTrait {

  /**
   * Returns a manifest with one part.
   */
  protected function manifest(string $href = 'index.html', string $version = '1.2'): string {
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="course" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <metadata><schema>ADL SCORM</schema><schemaversion>$version</schemaversion></metadata>
  <organizations default="org">
    <organization identifier="org">
      <title>Test course</title>
      <item identifier="i1" identifierref="r1"><title>Part 1</title></item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="r1" type="webcontent" adlcp:scormtype="sco" href="$href"/>
  </resources>
</manifest>
XML;
  }

  /**
   * Creates a ZIP archive.
   *
   * @param string $path
   *   Path of the new archive.
   * @param array<string, string> $files
   *   File contents keyed by their name in the archive.
   */
  protected function createZip(string $path, array $files): void {
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
    foreach ($files as $name => $content) {
      $this->assertTrue($zip->addFromString($name, $content));
    }
    $this->assertTrue($zip->close());
  }

}
