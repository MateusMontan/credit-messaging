<?php

namespace App\Messaging\Sns;

use App\Contracts\MessageHandler;
use App\Messaging\ExecutionResult;
use App\Messaging\IdempotentExecutor;
use App\Messaging\RetryPolicy;
use Aws\Sqs\SqsClient;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * O ConsumerRunner da fase 1, em SQS. O handler e a idempotencia sao os mesmos; muda o
 * mecanismo de entrega:
 *
 * - sucesso ou duplicada: DeleteMessage (o ack do SQS)
 * - handler falhou: nao apaga; ChangeMessageVisibility escolhe quando a mensagem volta
 *   (o backoff exponencial, sem filas de retry); quantas vezes ja veio e o ApproximateReceiveCount
 * - na 5a recepcao o SQS move a mensagem para a DLQ sozinho (redrive policy da fila)
 * - mensagem invalida: copiada para a DLQ e apagada (tentar de novo nao conserta)
 */
class SqsConsumerRunner
{
    private bool $stopped = false;

    private readonly LoggerInterface $logger;

    /** @param array<int, int> $delaysSeconds espera antes da 2a, 3a, 4a e 5a tentativa */
    public function __construct(
        private readonly SqsClient $sqs,
        private readonly IdempotentExecutor $executor,
        private readonly string $consumer,
        private readonly string $queueUrl,
        private readonly string $deadLetterQueueUrl,
        private readonly MessageHandler $handler,
        ?LoggerInterface $logger = null,
        private readonly array $delaysSeconds = [2, 4, 8, 16],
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
        $idleSince = microtime(true);

        while (! $this->stopped) {
            if ($maxMessages !== null && $processed >= $maxMessages) {
                break;
            }

            // uma mensagem por vez, como o prefetch 1 da fase 1; long polling de 1 s
            $result = $this->sqs->receiveMessage([
                'QueueUrl' => $this->queueUrl,
                'MaxNumberOfMessages' => 1,
                'WaitTimeSeconds' => 1,
                'AttributeNames' => ['ApproximateReceiveCount'],
                'MessageAttributeNames' => ['All'],
            ]);

            $message = $result['Messages'][0] ?? null;

            if ($message !== null) {
                $this->process($message);
                $processed++;
                $idleSince = microtime(true);
            } elseif ($idleTimeoutSeconds !== null && microtime(true) - $idleSince >= $idleTimeoutSeconds) {
                break;
            }
        }

        return $processed;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    /** @param array<string, mixed> $message */
    public function process(array $message): void
    {
        try {
            [$payload, $messageId] = $this->decode($message);
        } catch (Throwable $e) {
            $this->logger->error("[{$this->consumer}] mensagem invalida: {$e->getMessage()}");
            $this->moveToDeadLetterQueue($message);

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
            $this->retryLater($message);

            return;
        }

        if ($result === ExecutionResult::InProgress) {
            $this->logger->info("[{$this->consumer}] em andamento, tenta mais tarde: {$messageId}");
            $this->retryLater($message);

            return;
        }

        if ($result === ExecutionResult::Duplicate) {
            $this->logger->info("[{$this->consumer}] duplicada ignorada: {$messageId}");
        }

        $this->delete($message);
    }

    /** @param array<string, mixed> $message */
    private function retryLater(array $message): void
    {
        $failures = (int) ($message['Attributes']['ApproximateReceiveCount'] ?? 1);

        if ($failures >= RetryPolicy::MAX_ATTEMPTS) {
            // volta ja: a proxima recepcao estoura o maxReceiveCount e o SQS a leva para a DLQ
            $this->logger->warning("[{$this->consumer}] esgotou as tentativas, indo para a DLQ");
            $this->changeVisibility($message, 0);

            return;
        }

        $delay = $this->delaysSeconds[$failures - 1] ?? end($this->delaysSeconds);
        $this->changeVisibility($message, RetryPolicy::jitteredSeconds($delay));
    }

    /** @param array<string, mixed> $message */
    private function moveToDeadLetterQueue(array $message): void
    {
        $this->sqs->sendMessage([
            'QueueUrl' => $this->deadLetterQueueUrl,
            'MessageBody' => $message['Body'],
        ]);
        $this->delete($message);
    }

    /** @param array<string, mixed> $message */
    private function delete(array $message): void
    {
        $this->sqs->deleteMessage(['QueueUrl' => $this->queueUrl, 'ReceiptHandle' => $message['ReceiptHandle']]);
    }

    /** @param array<string, mixed> $message */
    private function changeVisibility(array $message, int $seconds): void
    {
        $this->sqs->changeMessageVisibility([
            'QueueUrl' => $this->queueUrl,
            'ReceiptHandle' => $message['ReceiptHandle'],
            'VisibilityTimeout' => $seconds,
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function decode(array $message): array
    {
        $messageId = $message['MessageAttributes']['message_id']['StringValue'] ?? '';

        if ($messageId === '') {
            throw new JsonException('mensagem sem message_id');
        }

        $payload = json_decode($message['Body'], true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($payload)) {
            throw new JsonException('payload nao e um objeto JSON');
        }

        return [$payload, $messageId];
    }
}
