<?php

namespace App\Messaging;

use App\Contracts\EventPublisher;
use Throwable;

/**
 * Publisher que guarda as mensagens em memoria. Serve para testes
 * e para rodar o fluxo sem broker.
 */
class InMemoryEventPublisher implements EventPublisher
{
    /** @var array<int, array{routing_key: string, payload: array<string, mixed>, message_id: string}> */
    public array $published = [];

    private ?Throwable $failure = null;

    public function failWith(Throwable $failure): void
    {
        $this->failure = $failure;
    }

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->published[] = [
            'routing_key' => $routingKey,
            'payload' => $payload,
            'message_id' => $messageId,
        ];
    }
}
