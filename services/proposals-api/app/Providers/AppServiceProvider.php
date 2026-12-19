<?php

namespace App\Providers;

use App\Contracts\EventPublisher;
use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\DeadLetterReprocessor;
use Illuminate\Support\ServiceProvider;
use PhpAmqpLib\Connection\AMQPStreamConnection;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Trocar de broker (fase 2: SNS) e trocar esta unica linha de binding.
        // A conexao so abre quando alguem pede o publisher.
        $this->app->singleton(EventPublisher::class, function (): EventPublisher {
            $config = config('rabbitmq');

            $connection = new AMQPStreamConnection(
                $config['host'],
                $config['port'],
                $config['user'],
                $config['password'],
                $config['vhost'],
            );

            return new AmqpEventPublisher($connection->channel(), $config['exchange']);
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
