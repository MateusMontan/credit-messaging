<?php

namespace App\Console\Commands;

use App\Messaging\ConsumerRunner;
use App\Messaging\IdempotentExecutor;
use App\Messaging\RedisIdempotencyStore;
use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsTopology;
use App\Messaging\Sns\SqsConsumerRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Connection\AMQPStreamConnection;

class ConsumerRunCommand extends Command
{
    protected $signature = 'consumer:run
        {name : Nome do consumer (ver config/consumers.php)}
        {--max= : Encerra depois de N mensagens}
        {--idle= : Encerra depois de N segundos sem mensagens}';

    protected $description = 'Consome uma fila (RabbitMQ ou SQS, conforme MESSAGING_DRIVER) aplicando o handler do consumer';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $consumers = config('consumers');

        if (! isset($consumers[$name])) {
            $this->error("Consumer desconhecido: {$name}. Disponiveis: ".implode(', ', array_keys($consumers)));

            return self::FAILURE;
        }

        $connection = null;
        $executor = new IdempotentExecutor(new RedisIdempotencyStore());
        $handler = $this->laravel->make($consumers[$name]['handler']);

        if (config('messaging.driver') === 'sns') {
            $sqs = AwsClients::sqs();
            $topology = new SnsTopology(AwsClients::sns(), $sqs, config('messaging.sns.prefix'), config('messaging.sns.topic'));

            $runner = new SqsConsumerRunner(
                $sqs,
                $executor,
                $name,
                $sqs->getQueueUrl(['QueueName' => $topology->queueName($consumers[$name]['queue'])])['QueueUrl'],
                $sqs->getQueueUrl(['QueueName' => $topology->deadLetterQueueName($consumers[$name]['queue'])])['QueueUrl'],
                $handler,
                Log::channel(),
            );
        } else {
            $config = config('rabbitmq');
            $connection = new AMQPStreamConnection(
                $config['host'], $config['port'], $config['user'], $config['password'], $config['vhost'],
            );

            $runner = new ConsumerRunner(
                $connection->channel(),
                $executor,
                $name,
                $consumers[$name]['queue'],
                $handler,
                Log::channel(),
            );
        }

        $this->listenForShutdown($runner);
        $this->info("Consumer {$name} lendo de {$consumers[$name]['queue']}. Ctrl+C para encerrar.");

        $processed = $runner->consume(
            $this->option('max') !== null ? (int) $this->option('max') : null,
            $this->option('idle') !== null ? (int) $this->option('idle') : null,
        );

        $connection?->close();
        $this->info("Consumer encerrado. {$processed} mensagem(ns) processada(s).");

        return self::SUCCESS;
    }

    private function listenForShutdown(ConsumerRunner|SqsConsumerRunner $runner): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $runner->stop());
        pcntl_signal(SIGINT, fn () => $runner->stop());
    }
}
