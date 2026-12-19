<?php

namespace App\Console\Commands;

use App\Messaging\RabbitMq\Topology;
use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsTopology;
use Illuminate\Console\Command;

class SnsSetupCommand extends Command
{
    protected $signature = 'sns:setup';

    protected $description = 'Cria o topico SNS, as filas SQS, as DLQs e as assinaturas (idempotente)';

    public function handle(): int
    {
        (new SnsTopology(
            AwsClients::sns(),
            AwsClients::sqs(),
            config('messaging.sns.prefix'),
            config('messaging.sns.topic'),
        ))->declare();

        $this->info('Topologia SNS + SQS declarada: '.implode(', ', Topology::queues()));

        return self::SUCCESS;
    }
}
