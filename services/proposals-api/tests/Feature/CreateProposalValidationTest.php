<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateProposalValidationTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Maria Silva',
            'customer_document' => '12345678909',
            'customer_email' => 'maria@example.com',
            'amount_cents' => 500000,
            'term_months' => 24,
        ], $overrides);
    }

    public function test_requires_all_fields(): void
    {
        $this->postJson('/api/proposals', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'customer_name',
                'customer_document',
                'customer_email',
                'amount_cents',
                'term_months',
            ]);

        $this->assertDatabaseCount('proposals', 0);
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_invalid_values(string $field, mixed $value): void
    {
        $this->postJson('/api/proposals', $this->validPayload([$field => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        $this->assertDatabaseCount('proposals', 0);
    }

    public static function invalidValues(): array
    {
        return [
            'amount zero' => ['amount_cents', 0],
            'amount negative' => ['amount_cents', -100],
            'amount not integer' => ['amount_cents', 'abc'],
            'term zero' => ['term_months', 0],
            'term above 120' => ['term_months', 121],
            'document with letters' => ['customer_document', '1234567890a'],
            'document too short' => ['customer_document', '123'],
            'email invalid' => ['customer_email', 'nao-e-um-email'],
            'name too long' => ['customer_name', str_repeat('a', 256)],
        ];
    }

    public function test_ignores_status_sent_by_the_client(): void
    {
        $this->postJson('/api/proposals', $this->validPayload(['status' => 'approved']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
    }
}
