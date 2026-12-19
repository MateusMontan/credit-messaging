<?php

namespace Tests\Feature\Messaging;

use App\Contracts\EventPublisher;
use App\Messaging\RabbitMq\AmqpEventPublisher;
use App\Messaging\RabbitMq\DeadLetterReprocessor;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Precisa do RabbitMQ no ar: php artisan test --group=integration
 */
#[Group('integration')]
class CommandsIntegrationTest extends TestCase
{
    public function test_rabbitmq_setup_declares_the_topology(): void
    {
        $this->artisan('rabbitmq:setup')
            ->expectsOutputToContain('Topologia declarada: contract.q, signature.q, notification.q, audit.q')
            ->assertSuccessful();
    }

    public function test_consumer_run_exits_after_the_idle_timeout_on_an_empty_queue(): void
    {
        $this->artisan('rabbitmq:setup')->assertSuccessful();

        $this->artisan('consumer:run', ['name' => 'notification', '--idle' => 2])
            ->expectsOutputToContain('0 mensagem(ns) processada(s)')
            ->assertSuccessful();
    }

    public function test_the_provider_binds_the_amqp_publisher_and_the_reprocessor(): void
    {
        $this->assertInstanceOf(AmqpEventPublisher::class, $this->app->make(EventPublisher::class));
        $this->assertInstanceOf(DeadLetterReprocessor::class, $this->app->make(DeadLetterReprocessor::class));
    }
}
