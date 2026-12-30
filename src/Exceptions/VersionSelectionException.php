<?php

namespace Kazaminosuke\ModManager\Exceptions;

use RuntimeException;
use Throwable;

final class VersionSelectionException extends RuntimeException
{
    public const NO_MATCH = 'no_match';

    public const NO_FILE = 'no_file';

    public const UNAVAILABLE = 'source_error';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct(match ($reason) {
            self::NO_MATCH => 'No compatible versions found',
            self::NO_FILE => 'No downloadable file found',
            default => 'The version list is temporarily unavailable.',
        }, previous: $previous);
    }
}
