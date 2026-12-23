<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutboxPruneCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_removes_only_events_published_before_the_retention_window(): void
    {
        $old = $this->event(publishedDaysAgo: 8);
        $recent = $this->event(publishedDaysAgo: 6);
        $pending = $this->event(publishedDaysAgo: null, createdDaysAgo: 30);

        $this->artisan('outbox:prune')
            ->expectsOutputToContain('1 evento(s) removido(s)')
            ->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($pending);
    }

    public function test_the_retention_in_days_is_configurable(): void
    {
        $event = $this->event(publishedDaysAgo: 2);

        $this->artisan('outbox:prune', ['--days' => 1])->assertSuccessful();

        $this->assertModelMissing($event);
    }

    public function test_deletes_everything_expired_even_when_it_does_not_fit_in_one_batch(): void
    {
        foreach (range(1, 5) as $i) {
            $this->event(publishedDaysAgo: 10);
        }

        $this->artisan('outbox:prune', ['--batch' => 2])
            ->expectsOutputToContain('5 evento(s) removido(s)')
            ->assertSuccessful();

        $this->assertSame(0, OutboxEvent::count());
    }

    public function test_rejects_values_that_would_delete_too_much_or_loop(): void
    {
        $event = $this->event(publishedDaysAgo: 0);

        foreach ([['--days' => 0], ['--days' => 'abc'], ['--batch' => 0]] as $options) {
            $this->artisan('outbox:prune', $options)->assertFailed();
        }

        $this->assertModelExists($event);
    }

    private function event(?int $publishedDaysAgo, int $createdDaysAgo = 0): OutboxEvent
    {
        $event = new OutboxEvent([
            'message_id' => (string) Str::uuid(),
            'event_type' => 'proposta.aprovada',
            'payload' => ['proposal_id' => 1],
            'published_at' => $publishedDaysAgo === null ? null : now()->subDays($publishedDaysAgo),
        ]);
        $event->created_at = now()->subDays($createdDaysAgo);
        $event->save();

        return $event;
    }
}
