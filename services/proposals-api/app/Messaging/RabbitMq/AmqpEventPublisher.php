<?php

namespace App\Messaging\RabbitMq;

use App\Contracts\EventPublisher;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

/**
 * Publica no RabbitMQ so considerando a mensagem entregue quando o broker confirma
 * (publisher confirms) e quando ela chegou a pelo menos uma fila (mandatory).
 * Sem isso, o relay marcaria como publicado um evento que o broker descartou.
 */
class AmqpEventPublisher implements EventPublisher
{
    private bool $nacked = false;

    private ?string $unroutable = null;

    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly string $exchange,
        private readonly int $confirmTimeoutSeconds = 5,
    ) {
        $this->channel->confirm_select();
        $this->channel->set_ack_handler(fn () => true);
        $this->channel->set_nack_handler(function (): bool {
            $this->nacked = true;

            return true;
        });
        $this->channel->set_return_listener(function ($code, $text, $exchange, $routingKey): void {
            $this->unroutable = "{$text} (routing key {$routingKey})";
        });
    }

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        $this->nacked = false;
        $this->unroutable = null;

        $message = new AMQPMessage(
            json_encode($payload, JSON_THROW_ON_ERROR),
            [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => $messageId,
            ],
        );

        $this->channel->basic_publish($message, $this->exchange, $routingKey, true);
        $this->channel->wait_for_pending_acks_returns($this->confirmTimeoutSeconds);

        if ($this->unroutable !== null) {
            throw new RuntimeException("Mensagem sem fila de destino: {$this->unroutable}");
        }

        if ($this->nacked) {
            throw new RuntimeException('O broker recusou a mensagem (nack).');
        }
    }
}
