<?php

namespace Tests\Feature;

use Tests\TestCase;

class ConsumerRunCommandTest extends TestCase
{
    public function test_fails_for_an_unknown_consumer(): void
    {
        $this->artisan('consumer:run', ['name' => 'inexistente'])
            ->expectsOutputToContain('Consumer desconhecido: inexistente. Disponiveis: contract, signature, notification')
            ->assertFailed();
    }
}
