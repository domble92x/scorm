<?php

declare(strict_types=1);

namespace Drupal\scorm_player;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Reads the parts of a course and their start files from imsmanifest.xml.
 */
class ManifestParser {

  /**
   * Parses a manifest.
   *
   * @param string $xml
   *   Content of imsmanifest.xml.
   * @param string[] $files
   *   Paths of all files in the package.
   *
   * @return array{version: string, title: string, items: list<array{title: string, path: string, suffix: string}>}
   *   The version is '1.2', '2004' or empty. The suffix of an item is the query
   *   string and fragment for its start file.
   *
   * @throws \Drupal\scorm_player\InvalidPackageException
   */
  public function parse(string $xml, array $files): array {
    $previous = libxml_use_internal_errors(TRUE);
    $document = new \DOMDocument();
    // External entities are not loaded or replaced: LIBXML_NOENT and
    // LIBXML_DTDLOAD are deliberately not set.
    $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
      throw new InvalidPackageException(new TranslatableMarkup('The file imsmanifest.xml is not valid XML.'));
    }

    // Namespaces differ between SCORM versions, so only compare local names.
    $xpath = new \DOMXPath($document);
    $root = $document->documentElement;

    $resources = [];
    foreach ($xpath->query('./*[local-name()="resources"]/*[local-name()="resource"]', $root) as $resource) {
      assert($resource instanceof \DOMElement);
      if ($resource->getAttribute('href') !== '') {
        $resources[$resource->getAttribute('identifier')] = $this->getBase($resource) . trim($resource->getAttribute('href'));
      }
    }

    $organization = $this->getOrganization($xpath, $root);
    $title = $organization ? $this->getTitle($xpath, $organization) : '';
    $items = [];
    if ($organization) {
      foreach ($xpath->query('.//*[local-name()="item"][@identifierref]', $organization) as $item) {
        assert($item instanceof \DOMElement);
        $href = $resources[$item->getAttribute('identifierref')] ?? NULL;
        if ($href !== NULL && $item->getAttribute('isvisible') !== 'false') {
          $items[] = $this->buildItem($this->getTitle($xpath, $item), $href, $item->getAttribute('parameters'), $files);
        }
      }
    }
    // Packages without a usable organization: start with the first resource.
    if (!$items && $resources) {
      $items[] = $this->buildItem($title, reset($resources), '', $files);
    }
    if (!$items) {
      throw new InvalidPackageException(new TranslatableMarkup('The file imsmanifest.xml does not name a start file.'));
    }

    $schema_version = (string) $xpath->evaluate('string(./*[local-name()="metadata"]/*[local-name()="schemaversion"])', $root);
    return [
      'version' => match (TRUE) {
        str_contains($schema_version, '1.2') => '1.2',
        // SCORM 2004 2nd edition calls itself "CAM 1.3".
        str_contains($schema_version, '2004'), str_contains($schema_version, '1.3') => '2004',
        default => '',
      },
      'title' => $title !== '' ? $title : $items[0]['title'],
      'items' => $items,
    ];
  }

  /**
   * Normalizes a path inside a package.
   *
   * @return string|null
   *   The path without "." segments and with forward slashes, or NULL if it is
   *   empty or could point outside the package.
   */
  public static function normalizePath(string $path): ?string {
    // Some Windows tools write backslashes into ZIP files.
    $path = str_replace('\\', '/', $path);
    if (str_starts_with($path, '/') || preg_match('/^[a-z]:|[\x00-\x1f\x7f]/i', $path)) {
      return NULL;
    }
    $segments = array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== '' && $segment !== '.');
    if (!$segments || in_array('..', $segments, TRUE)) {
      return NULL;
    }
    return implode('/', $segments);
  }

  /**
   * Returns the default organization, or the first one.
   */
  private function getOrganization(\DOMXPath $xpath, \DOMElement $root): ?\DOMElement {
    $first = NULL;
    $default = (string) $xpath->evaluate('string(./*[local-name()="organizations"]/@default)', $root);
    foreach ($xpath->query('./*[local-name()="organizations"]/*[local-name()="organization"]', $root) as $organization) {
      assert($organization instanceof \DOMElement);
      if ($organization->getAttribute('identifier') === $default) {
        return $organization;
      }
      $first ??= $organization;
    }
    return $first;
  }

  /**
   * Returns the title of an organization or item.
   */
  private function getTitle(\DOMXPath $xpath, \DOMElement $element): string {
    return (string) $xpath->evaluate('normalize-space(./*[local-name()="title"])', $element);
  }

  /**
   * Joins the xml:base attributes that apply to a resource.
   */
  private function getBase(\DOMElement $resource): string {
    $base = '';
    for ($element = $resource; $element instanceof \DOMElement; $element = $element->parentNode) {
      $base = $element->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'base') . $base;
    }
    return $base;
  }

  /**
   * Builds an item and checks that its start file is part of the package.
   */
  private function buildItem(string $title, string $href, string $parameters, array $files): array {
    $length = strcspn($href, '?#');
    $suffix = substr($href, $length);
    $path = self::normalizePath(rawurldecode(substr($href, 0, $length)));
    if ($path === NULL || !in_array($path, $files, TRUE)) {
      throw new InvalidPackageException(new TranslatableMarkup('The start file %file is not part of the package.', ['%file' => $href]));
    }

    // Parameters may start with "?", "&", "#" or nothing at all.
    $parameters = trim($parameters);
    if (str_starts_with($parameters, '#')) {
      $suffix .= $parameters;
    }
    elseif (($parameters = ltrim($parameters, '?&')) !== '') {
      [$query, $fragment] = explode('#', $suffix, 2) + [1 => NULL];
      $suffix = $query . ($query === '' ? '?' : '&') . $parameters . ($fragment === NULL ? '' : '#' . $fragment);
    }

    return [
      'title' => $title !== '' ? $title : basename($path),
      'path' => $path,
      'suffix' => $suffix,
    ];
  }

}
