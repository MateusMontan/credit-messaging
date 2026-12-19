<?php

namespace App\Contracts;

/**
 * Porta de saida para o broker. O relay conhece so esta interface:
 * trocar RabbitMQ por SNS (fase 2) nao mexe na regra de negocio.
 */
interface EventPublisher
{
    /**
     * Publica uma mensagem. Deve lancar excecao se o broker nao confirmar.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $routingKey, array $payload, string $messageId): void;
}
