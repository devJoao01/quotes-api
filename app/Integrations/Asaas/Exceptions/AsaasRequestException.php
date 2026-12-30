<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Exceptions;

use RuntimeException;

class AsaasRequestException extends RuntimeException
{
    /** @param list<string> $providerErrorCodes */
    public function __construct(
        public readonly string $operation,
        public readonly string $category,
        public readonly ?int $httpStatus = null,
        public readonly array $providerErrorCodes = [],
        public readonly bool $outcomeUnknown = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct('Não foi possível concluir a operação no Asaas.');
    }
}
