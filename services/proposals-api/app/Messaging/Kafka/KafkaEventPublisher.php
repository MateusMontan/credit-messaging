<?php

namespace App\Messaging\Kafka;

use App\Contracts\EventPublisher;
use Illuminate\Http\Client\Factory;

/**
 * Publica no topico Kafka pelo HTTP Proxy do Redpanda (sem a extensao rdkafka no PHP).
 *
 * - A chave da mensagem e o id da proposta: o Kafka so garante ordem dentro de uma particao,
 *   e a chave decide a particao, entao todos os eventos de uma proposta ficam em ordem.
 * - O formato json.v2 do proxy nao leva headers, entao message_id e event_type viajam dentro
 *   do valor (um "envelope"), em vez de atributos como no SNS ou propriedades como no AMQP.
 * - Lanca excecao se o proxy nao aceitar, e o relay nao marca o evento como publicado.
 */
class KafkaEventPublisher implements EventPublisher
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $proxyUrl,
        private readonly string $topic,
    ) {}

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        $this->http
            ->withHeaders(['Content-Type' => 'application/vnd.kafka.json.v2+json'])
            ->withBody(json_encode([
                'records' => [[
                    'key' => (string) ($payload['proposal_id'] ?? $messageId),
                    'value' => [
                        'message_id' => $messageId,
                        'event_type' => $routingKey,
                        'payload' => $payload,
                    ],
                ]],
            ], JSON_THROW_ON_ERROR), 'application/vnd.kafka.json.v2+json')
            ->timeout(5)
            ->post(rtrim($this->proxyUrl, '/').'/topics/'.$this->topic)
            ->throw();
    }
}
