<?php

declare(strict_types=1);

namespace Drupal\scorm_player\PathProcessor;

use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves the files of a package below /system/files/.
 *
 * Web servers often answer URLs that end with .js or .css themselves, with 404
 * if there is no such file. Configurations for Drupal make an exception for
 * /system/files/, because private files need it.
 *
 * Routes cannot match variable depths, so the path inside the package becomes a
 * query parameter of the route scorm_player.content.
 *
 * @see \Drupal\system\PathProcessor\PathProcessorFiles
 */
class ContentPathProcessor implements InboundPathProcessorInterface, OutboundPathProcessorInterface {

  /**
   * Name of the query parameter.
   */
  public const string PARAMETER = 'scorm_player_path';

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request): string {
    if (preg_match('#^/system/files/scorm-player/(\d+)/(.+)$#s', $path, $matches)) {
      $request->query->set(self::PARAMETER, $matches[2]);
      return '/scorm-player/' . $matches[1] . '/content';
    }
    return $path;
  }

  /**
   * {@inheritdoc}
   */
  public function processOutbound($path, &$options = [], ?Request $request = NULL, ?BubbleableMetadata $bubbleable_metadata = NULL): string {
    return preg_replace('#^/scorm-player/(\d+)/content$#', '/system/files/scorm-player/$1', $path);
  }

}
