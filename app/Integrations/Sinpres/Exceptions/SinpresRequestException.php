<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Exceptions;

use RuntimeException;

class SinpresRequestException extends RuntimeException
{
    public function __construct(
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct('Não foi possível consultar o catálogo de materiais. Tente novamente mais tarde.');
    }
}
