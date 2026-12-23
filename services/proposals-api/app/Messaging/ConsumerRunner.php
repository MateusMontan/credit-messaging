<?php

namespace App\Messaging;

use App\Contracts\MessageHandler;
use App\Messaging\RabbitMq\Topology;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Le de uma fila, roda o handler com idempotencia e confirma ou rejeita a mensagem.
 *
 * - sucesso ou duplicada: ack
 * - handler falhou: republica na fila de retry da tentativa (backoff exponencial) e da ack
 *   no original; na 5a falha, nack sem requeue e a DLX leva para a DLQ
 * - mensagem invalida: nack sem requeue direto (tentar de novo nao conserta)
 */
class ConsumerRunner
{
    private bool $stopped = false;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly IdempotentExecutor $executor,
        private readonly string $consumer,
        private readonly string $queue,
        private readonly MessageHandler $handler,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Consome ate stop(), ate $maxMessages ou ate ficar $idleTimeoutSeconds sem mensagens.
     *
     * @return int quantas mensagens foram processadas
     */
    public function consume(?int $maxMessages = null, ?int $idleTimeoutSeconds = null): int
    {
        $processed = 0;

        // publicar numa fila que nao existe descarta a mensagem sem erro, entao o consumer
        // garante as filas de retry mesmo que o setup seja de uma versao anterior
        Topology::declareRetryQueues($this->channel, $this->queue);

        // uma mensagem por vez: o broker so entrega a proxima depois do ack
        $this->channel->basic_qos(0, 1, false);
        $this->channel->basic_consume(
            $this->queue,
            '',
            false,
            false,
            false,
            false,
            function (AMQPMessage $message) use (&$processed): void {
                $this->process($message);
                $processed++;
            },
        );

        $idleSince = microtime(true);
        $lastProcessed = 0;

        while (! $this->stopped && $this->channel->is_consuming()) {
            if ($maxMessages !== null && $processed >= $maxMessages) {
                break;
            }

            try {
                // espera curta, para reagir ao stop() e ao limite de ociosidade
                $this->channel->wait(null, false, 1);
            } catch (AMQPTimeoutException) {
                // sem mensagens neste intervalo
            }

            if ($processed !== $lastProcessed) {
                $lastProcessed = $processed;
                $idleSince = microtime(true);
            }

            if ($idleTimeoutSeconds !== null && microtime(true) - $idleSince >= $idleTimeoutSeconds) {
                break;
            }
        }

        return $processed;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    public function process(AMQPMessage $message): void
    {
        try {
            [$payload, $messageId] = $this->decode($message);
        } catch (Throwable $e) {
            $this->logger->error("[{$this->consumer}] mensagem invalida: {$e->getMessage()}");
            $message->nack(false);

            return;
        }

        try {
            $result = $this->executor->run(
                $this->consumer,
                $messageId,
                fn () => $this->handler->handle($payload, $messageId),
            );
        } catch (Throwable $e) {
            $this->logger->error("[{$this->consumer}] falha em {$messageId}: {$e->getMessage()}");
            $this->retryOrDeadLetter($message);

            return;
        }

        if ($result === ExecutionResult::InProgress) {
            $this->logger->info("[{$this->consumer}] em andamento, tenta mais tarde: {$messageId}");
            $this->retryOrDeadLetter($message);

            return;
        }

        if ($result === ExecutionResult::Duplicate) {
            $this->logger->info("[{$this->consumer}] duplicada ignorada: {$messageId}");
        }

        $message->ack();
    }

    private function retryOrDeadLetter(AMQPMessage $message): void
    {
        $failures = $this->attemptsOf($message) + 1;
        $retryQueue = RetryPolicy::retryQueueFor($this->queue, $failures);

        if ($retryQueue === null) {
            $this->logger->warning("[{$this->consumer}] esgotou as tentativas, indo para a DLQ");
            $message->nack(false);

            return;
        }

        $headers = $message->has('application_headers')
            ? $message->get('application_headers')->getNativeData()
            : [];
        $headers['x-attempt'] = $failures;

        $retry = new AMQPMessage($message->getBody(), array_merge(
            $message->get_properties(),
            ['application_headers' => new AMQPTable($headers)],
        ));

        // exchange padrao: a routing key e o nome da fila de retry
        $this->channel->basic_publish($retry, '', $retryQueue);
        $message->ack();
    }

    private function attemptsOf(AMQPMessage $message): int
    {
        if (! $message->has('application_headers')) {
            return 0;
        }

        return (int) ($message->get('application_headers')->getNativeData()['x-attempt'] ?? 0);
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function decode(AMQPMessage $message): array
    {
        if (! $message->has('message_id') || $message->get('message_id') === '') {
            throw new JsonException('mensagem sem message_id');
        }

        $payload = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($payload)) {
            throw new JsonException('payload nao e um objeto JSON');
        }

        return [$payload, $message->get('message_id')];
    }
}
