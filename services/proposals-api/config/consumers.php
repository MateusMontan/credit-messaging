<?php

use App\Messaging\Handlers\GenerateContractHandler;
use App\Messaging\Handlers\RequestSignatureHandler;
use App\Messaging\Handlers\SendApprovalEmailHandler;

/*
 * Nome do consumer => fila de onde le e handler que aplica o efeito.
 * O nome tambem entra na chave de idempotencia (consumer:message_id).
 * O consumer de auditoria e um servico NestJS a parte (services/audit-consumer).
 */
return [
    'contract' => ['queue' => 'contract.q', 'handler' => GenerateContractHandler::class],
    'signature' => ['queue' => 'signature.q', 'handler' => RequestSignatureHandler::class],
    'notification' => ['queue' => 'notification.q', 'handler' => SendApprovalEmailHandler::class],
];
