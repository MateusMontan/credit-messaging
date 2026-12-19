<?php

namespace App\Contracts;

/**
 * O efeito de negocio de um consumer. Deve lancar excecao se falhar:
 * o runner decide o que fazer com a mensagem.
 */
interface MessageHandler
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload, string $messageId): void;
}
