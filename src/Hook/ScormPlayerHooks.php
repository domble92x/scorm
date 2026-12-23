<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\scorm_player\Install\Requirements\ScormPlayerRequirements;
use Drupal\scorm_player\InvalidPackageException;
use Drupal\scorm_player\PackageManager;
use Drupal\scorm_player\ScormField;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for the SCORM Player module.
 */
class ScormPlayerHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly PackageManager $packageManager,
    private readonly AccountInterface $currentUser,
    private readonly MessengerInterface $messenger,
    #[Autowire(service: 'logger.channel.scorm_player')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'scorm_player_page' => [
        'variables' => [
          'langcode' => '',
          'version' => '',
          'title' => '',
          'items' => [],
          'css' => '',
          'js' => '',
        ],
      ],
    ];
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return ScormPlayerRequirements::getRequirements();
  }

  /**
   * Implements hook_form_FORM_ID_alter() for field_config_edit_form.
   */
  #[Hook('form_field_config_edit_form_alter')]
  public function fieldConfigFormAlter(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $field = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if ($field instanceof FieldConfigInterface && $field->getType() === 'file') {
      $form['third_party_settings']['scorm_player']['enabled'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Unpack files as SCORM packages'),
        '#description' => $this->t('Allow the file extensions "scorm" and "zip" above. Then select the format "SCORM player" under "Manage display". Uploading requires the permission "Upload SCORM packages".'),
        '#default_value' => ScormField::isEnabled($field),
      ];
    }
  }

  /**
   * Implements hook_entity_bundle_field_info_alter().
   */
  #[Hook('entity_bundle_field_info_alter')]
  public function entityBundleFieldInfoAlter(array &$fields, EntityTypeInterface $entity_type, string $bundle): void {
    foreach ($fields as $field) {
      if (ScormField::isEnabled($field)) {
        $field->addConstraint('ScormPackage');
      }
    }
  }

  /**
   * Implements hook_entity_insert() and hook_entity_update().
   */
  #[Hook('entity_insert')]
  #[Hook('entity_update')]
  public function entitySave(EntityInterface $entity): void {
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if (!ScormField::isEnabled($definition)) {
        continue;
      }
      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        foreach ($entity->getTranslation($langcode)->get($name)->referencedEntities() as $file) {
          $this->extract($file);
        }
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for file entities.
   */
  #[Hook('file_delete')]
  public function fileDelete(FileInterface $file): void {
    $this->packageManager->delete($file->id());
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->packageManager->deleteUnused();
  }

  /**
   * Unpacks a file, if the current user may do that.
   *
   * The validation usually refuses other files before. It does not run for all
   * ways to save content, therefore everything is checked again here.
   */
  private function extract(FileInterface $file): void {
    if ($this->packageManager->getPackage($file)) {
      return;
    }
    if (!$this->currentUser->hasPermission('upload scorm packages')) {
      $reason = $this->t('You are not allowed to upload SCORM packages.');
    }
    else {
      try {
        $this->packageManager->extract($file);
        return;
      }
      catch (InvalidPackageException $e) {
        $reason = $e->reason;
      }
    }
    $this->messenger->addWarning($this->t('The SCORM package %file was not unpacked: @reason', [
      '%file' => $file->getFilename(),
      '@reason' => $reason,
    ]));
    $this->logger->warning('The SCORM package %file (file ID @id) was not unpacked: @reason', [
      '%file' => $file->getFilename(),
      '@id' => $file->id(),
      '@reason' => $reason,
    ]);
  }

}
