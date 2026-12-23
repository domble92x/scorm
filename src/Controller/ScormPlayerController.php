<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Controller;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\file\FileReferenceResolver;
use Drupal\scorm_player\PackageManager;
use Drupal\scorm_player\PathProcessor\ContentPathProcessor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Delivers the player page and the unpacked files.
 */
class ScormPlayerController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly PackageManager $packageManager,
    private readonly FileReferenceResolver $referenceResolver,
    private readonly RendererInterface $renderer,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ModuleExtensionList $moduleList,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    #[Autowire(service: 'file.mime_type.guesser')]
    private readonly MimeTypeGuesserInterface $mimeTypeGuesser,
  ) {}

  /**
   * Allows access to everyone who may view content with this package.
   *
   * The access check of the file itself is not used, because it allows
   * everything that is stored in public://, even for unpublished content.
   */
  public function access(FileInterface $file, AccountInterface $account): AccessResultInterface {
    foreach ($this->referenceResolver->getReferences($file) as $usage) {
      $entity = $this->referenceResolver->loadEntityFromUsage($usage);
      $operation = $usage->revisionId ? 'view revision' : 'view';
      if ($entity->access($operation, $account) && $entity->get($usage->fieldName)->access('view', $account)) {
        return AccessResult::allowed()->setCacheMaxAge(0);
      }
    }
    return AccessResult::forbidden()->setCacheMaxAge(0);
  }

  /**
   * Shows the page with the SCORM API and the frame for the course.
   */
  public function play(FileInterface $file): Response {
    $package = $this->packageManager->getPackage($file);
    if (!$package) {
      throw new NotFoundHttpException();
    }

    $base = Url::fromRoute('scorm_player.content', ['file' => $file->id()])->toString(TRUE)->getGeneratedUrl();
    // A language can be part of the query string, courses do not need it.
    $base = strtok($base, '?');
    $assets = $this->moduleList->getPath('scorm_player');
    $version = '?v=' . $this->moduleList->getExtensionInfo('scorm_player')['version'];
    $build = [
      '#theme' => 'scorm_player_page',
      '#langcode' => $this->languageManager->getCurrentLanguage()->getId(),
      '#version' => $package['version'],
      '#title' => $package['title'],
      '#items' => array_map(static fn (array $item): array => [
        'title' => $item['title'],
        'url' => $base . '/' . UrlHelper::encodePath($item['path']) . $item['suffix'],
      ], $package['items']),
      '#css' => $this->fileUrlGenerator->generateString($assets . '/css/player.css') . $version,
      '#js' => $this->fileUrlGenerator->generateString($assets . '/js/player.js') . $version,
    ];

    return new Response((string) $this->renderer->renderInIsolation($build), 200, [
      'Content-Type' => 'text/html; charset=UTF-8',
      'Cache-Control' => 'private, no-cache',
    ]);
  }

  /**
   * Delivers a file of the package.
   */
  public function content(FileInterface $file, Request $request): BinaryFileResponse {
    $path = $request->query->get(ContentPathProcessor::PARAMETER, '');
    $uri = $this->packageManager->getContentUri($file, $path);
    if ($uri === NULL) {
      throw new NotFoundHttpException();
    }

    $response = new BinaryFileResponse($uri, 200, [
      'Content-Type' => $this->mimeTypeGuesser->guessMimeType($uri) ?? 'application/octet-stream',
    ], FALSE);
    // Browsers may keep files for an hour, shared caches may not keep them. A
    // replaced package is a new file with new URLs.
    $response->setPrivate();
    $response->setMaxAge(3600);
    return $response;
  }

}
