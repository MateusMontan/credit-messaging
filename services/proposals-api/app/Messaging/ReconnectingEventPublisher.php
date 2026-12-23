<?php

namespace App\Messaging;

use App\Contracts\EventPublisher;
use Closure;
use Throwable;

/**
 * Abre a conexao com o broker so na primeira publicacao e a descarta quando uma falha.
 * Sem isso o relay, que e um processo longo, continuava usando o canal fechado depois
 * de o broker reiniciar e so voltava a publicar se alguem o reiniciasse.
 *
 * A falha continua subindo: quem chamou nao pode dar o evento como publicado.
 */
class ReconnectingEventPublisher implements EventPublisher
{
    private ?EventPublisher $connected = null;

    /** @param Closure(): EventPublisher $connect */
    public function __construct(private readonly Closure $connect) {}

    public function publish(string $routingKey, array $payload, string $messageId): void
    {
        try {
            $this->connected ??= ($this->connect)();
            $this->connected->publish($routingKey, $payload, $messageId);
        } catch (Throwable $e) {
            $this->connected = null;

            throw $e;
        }
    }
}
