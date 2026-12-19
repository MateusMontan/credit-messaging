<?php

namespace App\Messaging\Sns;

use App\Contracts\EventPublisher;
use Aws\Sns\SnsClient;

/**
 * Publica no topico SNS. A "routing key" da fase 1 vira o atributo event_type, e e nele que
 * os filtros das assinaturas decidem para quais filas a mensagem vai. O message_id viaja
 * como atributo (com RawMessageDelivery o corpo chega na fila exatamente como foi publicado).
 *
 * O SDK lanca excecao se o SNS nao aceitar a mensagem, entao o relay nao marca como publicado.
 * Diferente do RabbitMQ, o SNS aceita mensagem sem nenhuma assinatura interessada: nao existe
 * equivalente do "mandatory", e um evento sem destino some sem erro.
 */
class SnsEventPublisher implements EventPublisher
{
    public function __construct(
        private readonly SnsClient $sns,
        private readonly string $topicArn,
    ) {}

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        $this->sns->publish([
            'TopicArn' => $this->topicArn,
            'Message' => json_encode($payload, JSON_THROW_ON_ERROR),
            'MessageAttributes' => [
                'event_type' => ['DataType' => 'String', 'StringValue' => $routingKey],
                'message_id' => ['DataType' => 'String', 'StringValue' => $messageId],
            ],
        ]);
    }
}
