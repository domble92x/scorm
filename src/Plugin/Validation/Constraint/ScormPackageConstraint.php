<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that new files in a field are SCORM packages and may be uploaded.
 */
#[Constraint(
  id: 'ScormPackage',
  label: new TranslatableMarkup('SCORM package', [], ['context' => 'Validation']),
)]
class ScormPackageConstraint extends SymfonyConstraint {

  /**
   * Message for users without permission.
   */
  public string $accessMessage = 'You are not allowed to upload SCORM packages.';

}
