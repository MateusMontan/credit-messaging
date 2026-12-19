<?php

use App\Messaging\Handlers\GenerateContractHandler;
use App\Messaging\Handlers\SendApprovalEmailHandler;

/*
 * Nome do consumer => fila de onde le e handler que aplica o efeito.
 * O nome tambem entra na chave de idempotencia (consumer:message_id).
 * signature e audit entram nas etapas 6 e 8.
 */
return [
    'contract' => ['queue' => 'contract.q', 'handler' => GenerateContractHandler::class],
    'notification' => ['queue' => 'notification.q', 'handler' => SendApprovalEmailHandler::class],
];
