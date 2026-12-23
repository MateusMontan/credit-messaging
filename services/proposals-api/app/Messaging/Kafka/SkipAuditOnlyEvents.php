<?php

namespace App\Messaging\Kafka;

use App\Contracts\EventPublisher;

/**
 * Com AUDIT_SINK=kafka a auditoria le do topico, e a fila dela no broker fica sem
 * binding. Um evento que so interessa a auditoria nao teria destino no broker: o
 * RabbitMQ o recusaria (mandatory) e o relay pararia nele. Por isso ele nem vai ao broker.
 */
class SkipAuditOnlyEvents implements EventPublisher
{
    private const PREFIX = 'burnbox.';

    public function __construct(private readonly EventPublisher $broker) {}

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        if (str_starts_with($routingKey, self::PREFIX)) {
            return;
        }

        $this->broker->publish($routingKey, $payload, $messageId);
    }
}
