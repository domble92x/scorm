<?php

declare(strict_types=1);

namespace Drupal\Tests\scorm_player\Unit;

use Drupal\scorm_player\InvalidPackageException;
use Drupal\scorm_player\ManifestParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading imsmanifest.xml.
 */
#[CoversClass(ManifestParser::class)]
#[Group('scorm_player')]
class ManifestParserTest extends UnitTestCase {

  /**
   * Tests nested parts, xml:base, parameters and the default organization.
   */
  public function testParts(): void {
    $xml = <<<'XML'
<manifest xmlns="http://www.imsglobal.org/xsd/imscp_v1p1" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
  <metadata><schemaversion>CAM 1.3</schemaversion></metadata>
  <organizations default="second">
    <organization identifier="first"><item identifierref="a"><title>Wrong</title></item></organization>
    <organization identifier="second">
      <title> My  course </title>
      <item>
        <title>Chapter</title>
        <item identifierref="a" parameters="?page=1"><title>One</title></item>
        <item identifierref="b" parameters="&amp;page=2#top"><title>Two</title></item>
        <item identifierref="a" isvisible="false"><title>Hidden</title></item>
      </item>
    </organization>
  </organizations>
  <resources xml:base="content/">
    <resource identifier="a" href="a%20b.html"/>
    <resource identifier="b" xml:base="sub/" href="b.html?lang=de"/>
  </resources>
</manifest>
XML;
    $result = (new ManifestParser())->parse($xml, ['content/a b.html', 'content/sub/b.html']);
    $this->assertSame([
      'version' => '2004',
      'title' => 'My course',
      'items' => [
        ['title' => 'One', 'path' => 'content/a b.html', 'suffix' => '?page=1'],
        ['title' => 'Two', 'path' => 'content/sub/b.html', 'suffix' => '?lang=de&page=2#top'],
      ],
    ], $result);
  }

  /**
   * Tests manifests that cannot be used.
   */
  #[DataProvider('invalidManifests')]
  public function testInvalid(string $xml): void {
    $this->expectException(InvalidPackageException::class);
    (new ManifestParser())->parse($xml, ['index.html']);
  }

  /**
   * Provides invalid manifests.
   */
  public static function invalidManifests(): array {
    $resource = static fn (string $href): string => '<manifest><resources><resource identifier="r" href="' . $href . '"/></resources></manifest>';
    return [
      'empty' => [''],
      'no XML' => ['Hello'],
      'no start file' => ['<manifest/>'],
      'missing start file' => [$resource('other.html')],
      'start file outside' => [$resource('../index.html')],
      'start file outside, encoded' => [$resource('%2e%2e/index.html')],
      'external start file' => [$resource('https://example.com/index.html')],
      'script as start file' => [$resource('javascript:alert(1)')],
    ];
  }

  /**
   * Tests that a manifest cannot read files from the server.
   */
  public function testExternalEntity(): void {
    $secret = tempnam(sys_get_temp_dir(), 'scorm');
    file_put_contents($secret, 'secret');
    $xml = '<!DOCTYPE manifest [<!ENTITY x SYSTEM "file://' . $secret . '">]><manifest><organizations><organization><title>A&x;</title><item identifierref="r"><title>B&x;</title></item></organization></organizations><resources><resource identifier="r" href="index.html"/></resources></manifest>';
    $result = (new ManifestParser())->parse($xml, ['index.html']);
    unlink($secret);
    $this->assertStringNotContainsString('secret', print_r($result, TRUE));
  }

  /**
   * Tests normalizing paths.
   */
  #[DataProvider('paths')]
  public function testNormalizePath(string $path, ?string $expected): void {
    $this->assertSame($expected, ManifestParser::normalizePath($path));
  }

  /**
   * Provides paths.
   */
  public static function paths(): array {
    return [
      ['a/b.html', 'a/b.html'],
      ['./a//b.html', 'a/b.html'],
      ['a\\b.html', 'a/b.html'],
      ['a..b/c...html', 'a..b/c...html'],
      ['', NULL],
      ['.', NULL],
      ['../a', NULL],
      ['a/../../b', NULL],
      ['a\\..\\..\\b', NULL],
      ['/etc/passwd', NULL],
      ['\\\\server\\file', NULL],
      ['C:\\file', NULL],
      ["a\0b", NULL],
    ];
  }

}
