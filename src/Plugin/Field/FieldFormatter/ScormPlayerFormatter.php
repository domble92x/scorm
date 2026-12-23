<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\file\Plugin\Field\FieldFormatter\FileFormatterBase;
use Drupal\scorm_player\PackageManager;
use Drupal\scorm_player\ScormField;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows SCORM packages in a frame.
 */
#[FieldFormatter(
  id: 'scorm_player',
  label: new TranslatableMarkup('SCORM player'),
  field_types: [
    'file',
  ],
)]
class ScormPlayerFormatter extends FileFormatterBase {

  /**
   * The package manager.
   */
  protected PackageManager $packageManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->packageManager = $container->get(PackageManager::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return ScormField::isEnabled($field_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return ['height' => 700] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['height'] = [
      '#type' => 'number',
      '#title' => $this->t('Height'),
      '#field_suffix' => $this->t('pixels'),
      '#min' => 100,
      '#required' => TRUE,
      '#default_value' => $this->getSetting('height'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    return [$this->t('Height: @height pixels', ['@height' => $this->getSetting('height')])];
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($this->getEntitiesToView($items, $langcode) as $delta => $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      $package = $this->packageManager->getPackage($file);
      if ($package) {
        $url = Url::fromRoute('scorm_player.play', ['file' => $file->id()]);
        $elements[$delta] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['scorm-player']],
          '#attached' => ['library' => ['scorm_player/formatter']],
          'frame' => [
            '#type' => 'html_tag',
            '#tag' => 'iframe',
            '#attributes' => [
              'class' => ['scorm-player__frame'],
              'src' => $url->toString(),
              'title' => $package['title'],
              'height' => $this->getSetting('height'),
              'loading' => 'lazy',
              'allow' => 'autoplay; fullscreen',
              'allowfullscreen' => TRUE,
            ],
          ],
          'link' => [
            '#type' => 'link',
            '#title' => $this->t('Open course in a new tab'),
            '#url' => $url,
            '#attributes' => ['target' => '_blank', 'class' => ['scorm-player__link']],
          ],
        ];
      }
      else {
        $elements[$delta] = [
          '#markup' => $this->t('This course is not available yet. The content has to be saved again.'),
        ];
      }
      $elements[$delta]['#cache']['tags'] = $file->getCacheTags();
    }
    return $elements;
  }

}
