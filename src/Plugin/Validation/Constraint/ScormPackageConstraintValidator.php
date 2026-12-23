<?php

declare(strict_types=1);

namespace Drupal\scorm_player\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\scorm_player\InvalidPackageException;
use Drupal\scorm_player\PackageManager;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the ScormPackage constraint.
 */
class ScormPackageConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly PackageManager $packageManager,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof ScormPackageConstraint);
    assert($value instanceof EntityReferenceFieldItemListInterface);
    foreach ($value->referencedEntities() as $delta => $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      // Unpacked files were checked before, so others can edit the content.
      if ($this->packageManager->getPackage($file)) {
        continue;
      }
      if (!$this->currentUser->hasPermission('upload scorm packages')) {
        $this->context->buildViolation($constraint->accessMessage)
          ->atPath((string) $delta)
          ->addViolation();
        continue;
      }
      try {
        $this->packageManager->validate($file);
      }
      catch (InvalidPackageException $e) {
        $this->context->buildViolation($e->reason->getUntranslatedString(), $e->reason->getArguments())
          ->atPath((string) $delta)
          ->addViolation();
      }
    }
  }

}
