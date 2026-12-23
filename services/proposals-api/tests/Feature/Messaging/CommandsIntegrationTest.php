<?php

namespace Tests\Feature\Messaging;

use App\Contracts\EventPublisher;
use App\Messaging\Kafka\CompositeEventPublisher;
use App\Messaging\ReconnectingEventPublisher;
use App\Messaging\RabbitMq\DeadLetterReprocessor;
use App\Messaging\Sns\SnsEventPublisher;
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
        $this->assertInstanceOf(ReconnectingEventPublisher::class, $this->app->make(EventPublisher::class));
        $this->assertInstanceOf(DeadLetterReprocessor::class, $this->app->make(DeadLetterReprocessor::class));
    }

    public function test_sns_setup_declares_the_sns_and_sqs_topology(): void
    {
        config(['messaging.sns.prefix' => 'it-']);

        $this->artisan('sns:setup')
            ->expectsOutputToContain('Topologia SNS + SQS declarada: contract.q, signature.q, notification.q, audit.q')
            ->assertSuccessful();
    }

    public function test_consumer_run_reads_from_sqs_when_the_driver_is_sns(): void
    {
        config(['messaging.driver' => 'sns', 'messaging.sns.prefix' => 'it-']);
        $this->artisan('sns:setup')->assertSuccessful();

        $this->artisan('consumer:run', ['name' => 'notification', '--idle' => 2])
            ->expectsOutputToContain('0 mensagem(ns) processada(s)')
            ->assertSuccessful();
    }

    public function test_the_publisher_binding_follows_the_driver(): void
    {
        config(['messaging.driver' => 'sns', 'messaging.sns.prefix' => 'it-']);

        $this->assertInstanceOf(SnsEventPublisher::class, $this->app->make(EventPublisher::class));
    }

    public function test_the_kafka_audit_sink_adds_a_second_publisher_next_to_the_broker(): void
    {
        config(['messaging.audit_sink' => 'kafka']);

        $this->assertInstanceOf(CompositeEventPublisher::class, $this->app->make(EventPublisher::class));
    }
}
