<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Site\Settings;

/**
 * Checks what the module needs before it is installed and while it is used.
 */
class ScormPlayerRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    $requirements = [];
    if (!Settings::get('file_private_path')) {
      $requirements['scorm_player_private'] = [
        'title' => t('SCORM Player'),
        'value' => t('Private file directory missing'),
        'description' => t("SCORM packages are unpacked to the private file directory. Set <code>\$settings['file_private_path']</code> in settings.php to a directory outside the web root and rebuild the cache."),
        'severity' => RequirementSeverity::Error,
      ];
    }
    if (!class_exists(\ZipArchive::class)) {
      $requirements['scorm_player_zip'] = [
        'title' => t('SCORM Player'),
        'value' => t('PHP extension missing'),
        'description' => t('SCORM packages can only be unpacked with the PHP extension "zip".'),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

}
