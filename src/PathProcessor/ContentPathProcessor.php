<?php

declare(strict_types=1);

namespace Drupal\scorm_player\PathProcessor;

use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Moves the path inside a package to a query parameter.
 *
 * @see \Drupal\system\PathProcessor\PathProcessorFiles
 */
class ContentPathProcessor implements InboundPathProcessorInterface {

  /**
   * Name of the query parameter.
   */
  public const string PARAMETER = 'scorm_player_path';

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request): string {
    if (preg_match('#^(/scorm-player/\d+/content)/(.+)$#s', $path, $matches)) {
      $request->query->set(self::PARAMETER, $matches[2]);
      return $matches[1];
    }
    return $path;
  }

}
