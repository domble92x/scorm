<?php

declare(strict_types=1);

namespace Drupal\scorm_player;

use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\Core\Field\FieldDefinitionInterface;

/**
 * Tells whether a file field contains SCORM packages.
 */
final class ScormField {

  /**
   * Checks the setting "Unpack files as SCORM packages" of a field.
   */
  public static function isEnabled(FieldDefinitionInterface $field): bool {
    return $field->getType() === 'file'
      && $field instanceof ThirdPartySettingsInterface
      && $field->getThirdPartySetting('scorm_player', 'enabled', FALSE);
  }

}
