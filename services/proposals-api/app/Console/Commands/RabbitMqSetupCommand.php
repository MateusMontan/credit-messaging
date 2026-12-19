<?php

namespace App\Console\Commands;

use App\Messaging\RabbitMq\Topology;
use Illuminate\Console\Command;
use PhpAmqpLib\Connection\AMQPStreamConnection;

class RabbitMqSetupCommand extends Command
{
    protected $signature = 'rabbitmq:setup';

    protected $description = 'Declara exchanges, filas, bindings e DLQs no RabbitMQ (idempotente)';

    public function handle(): int
    {
        $config = config('rabbitmq');

        $connection = new AMQPStreamConnection(
            $config['host'],
            $config['port'],
            $config['user'],
            $config['password'],
            $config['vhost'],
        );

        Topology::declare($connection->channel());
        $connection->close();

        $this->info('Topologia declarada: '.implode(', ', Topology::queues()));

        return self::SUCCESS;
    }
}
