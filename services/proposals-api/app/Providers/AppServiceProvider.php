<?php

namespace App\Providers;

use App\Contracts\DeadLetterRedriver;
use App\Contracts\EventPublisher;
use App\Messaging\Kafka\CompositeEventPublisher;
use App\Messaging\Kafka\KafkaEventPublisher;
use App\Messaging\Kafka\SkipAuditOnlyEvents;
use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\DeadLetterReprocessor;
use App\Messaging\ReconnectingEventPublisher;
use App\Messaging\Sns\AwsClients;
use App\Messaging\Sns\SnsEventPublisher;
use App\Messaging\Sns\SnsTopology;
use App\Messaging\Sns\SqsDeadLetterReprocessor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use PhpAmqpLib\Connection\AMQPStreamConnection;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Trocar de broker e trocar MESSAGING_DRIVER (config/messaging.php): o relay e a API
        // so conhecem a interface. A conexao so abre quando alguem pede o publisher.
        // Com AUDIT_SINK=kafka (fase 3) o evento vai tambem para o topico Kafka da auditoria.
        $this->app->singleton(EventPublisher::class, function (): EventPublisher {
            $main = $this->brokerPublisher();

            if (config('messaging.audit_sink') !== 'kafka') {
                return $main;
            }

            return new CompositeEventPublisher(new SkipAuditOnlyEvents($main), new KafkaEventPublisher(
                Http::getFacadeRoot(),
                config('messaging.kafka.proxy_url'),
                config('messaging.kafka.topic'),
            ));
        });

        $this->app->singleton(DeadLetterReprocessor::class, function (): DeadLetterReprocessor {
            $config = config('rabbitmq');

            $connection = new AMQPStreamConnection(
                $config['host'],
                $config['port'],
                $config['user'],
                $config['password'],
                $config['vhost'],
            );

            return new DeadLetterReprocessor($connection->channel());
        });

        $this->app->bind(DeadLetterRedriver::class, function ($app): DeadLetterRedriver {
            if (config('messaging.driver') === 'sns') {
                return new SqsDeadLetterReprocessor(
                    AwsClients::sqs(),
                    new SnsTopology(AwsClients::sns(), AwsClients::sqs(), config('messaging.sns.prefix'), config('messaging.sns.topic')),
                );
            }

            return $app->make(DeadLetterReprocessor::class);
        });
    }

    private function brokerPublisher(): EventPublisher
    {
        if (config('messaging.driver') === 'sns') {
            $topology = new SnsTopology(
                AwsClients::sns(),
                AwsClients::sqs(),
                config('messaging.sns.prefix'),
                config('messaging.sns.topic'),
            );

            return new SnsEventPublisher(AwsClients::sns(), $topology->topicArn());
        }

        $config = config('rabbitmq');

        return new ReconnectingEventPublisher(function () use ($config): EventPublisher {
            $connection = new AMQPStreamConnection(
                $config['host'],
                $config['port'],
                $config['user'],
                $config['password'],
                $config['vhost'],
            );

            return new AmqpEventPublisher($connection->channel(), $config['exchange']);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
