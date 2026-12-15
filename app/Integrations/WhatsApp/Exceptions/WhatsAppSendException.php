<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Exceptions;

use RuntimeException;

class WhatsAppSendException extends RuntimeException
{
    public function __construct(
        public readonly ?int $httpStatus = null,
        public readonly ?int $providerErrorCode = null,
    ) {
        parent::__construct('Não foi possível confirmar a aceitação da mensagem pelo WhatsApp.');
    }
}
