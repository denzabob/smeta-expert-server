<?php

declare(strict_types=1);

namespace App\Services\Billing\AiTokens;

use RuntimeException;

/** An operation key was reused, or a finished operation was changed. */
final class AiTokenOperationConflictException extends RuntimeException {}
