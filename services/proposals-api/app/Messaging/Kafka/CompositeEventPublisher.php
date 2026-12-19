<?php

namespace App\Messaging\Kafka;

use App\Contracts\EventPublisher;

/**
 * Publica o mesmo evento em varios destinos, na ordem. Se um falhar, a excecao sobe e o relay
 * tenta o evento inteiro de novo: os destinos que ja receberam recebem outra copia (mesmo
 * message_id), por isso os consumers idempotentes continuam sendo obrigatorios. E o problema
 * do dual-write assumido: nao ha transacao entre dois brokers.
 */
class CompositeEventPublisher implements EventPublisher
{
    /** @var EventPublisher[] */
    private array $targets;

    public function __construct(EventPublisher ...$targets)
    {
        $this->targets = $targets;
    }

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        foreach ($this->targets as $target) {
            $target->publish($routingKey, $payload, $messageId);
        }
    }
}
