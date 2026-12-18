<?php

declare(strict_types=1);

namespace App\Service\Keys;

/**
 * The user has no key for this kind of work (models, voice, recognition).
 * Extends InvalidArgumentException: a job hitting it fails at once instead of retrying.
 */
final class MissingKeysException extends \InvalidArgumentException {}
