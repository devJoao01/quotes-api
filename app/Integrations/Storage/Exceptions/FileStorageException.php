<?php

declare(strict_types=1);

namespace App\Integrations\Storage\Exceptions;

use RuntimeException;

class FileStorageException extends RuntimeException
{
    public function __construct(public readonly string $operation)
    {
        parent::__construct('File storage operation failed: '.$operation.'.');
    }
}
