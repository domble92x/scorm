<?php

declare(strict_types=1);

namespace Drupal\scorm_player;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Thrown if a file is not a SCORM package that can be played safely.
 */
class InvalidPackageException extends \RuntimeException {

  public function __construct(
    public readonly TranslatableMarkup $reason,
    ?\Throwable $previous = NULL,
  ) {
    // The untranslated text is enough here, users see $reason.
    parent::__construct($reason->getUntranslatedString(), 0, $previous);
  }

}
