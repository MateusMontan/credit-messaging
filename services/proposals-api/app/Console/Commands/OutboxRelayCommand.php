<?php

namespace App\Console\Commands;

use App\Messaging\OutboxRelay;
use Illuminate\Console\Command;
use Throwable;

class OutboxRelayCommand extends Command
{
    protected $signature = 'outbox:relay
        {--once : Publica o que estiver pendente e encerra}
        {--sleep=2 : Segundos de espera entre as rodadas}
        {--batch=100 : Maximo de eventos por rodada}';

    protected $description = 'Publica no broker os eventos pendentes da outbox';

    private bool $running = true;

    public function handle(OutboxRelay $relay): int
    {
        $batch = (int) $this->option('batch');

        if ($this->option('once')) {
            return $this->runOnce($relay, $batch);
        }

        $this->listenForShutdown();
        $this->info('Relay da outbox em execucao. Ctrl+C para encerrar.');

        while ($this->running) {
            try {
                $this->runOnce($relay, $batch, quietWhenEmpty: true);
            } catch (Throwable $e) {
                // o loop continua: o evento segue pendente e sera tentado de novo
                $this->error($e->getMessage());
            }

            $this->sleepBetweenRounds();
        }

        $this->info('Relay encerrado.');

        return self::SUCCESS;
    }

    private function runOnce(OutboxRelay $relay, int $batch, bool $quietWhenEmpty = false): int
    {
        try {
            $count = $relay->publishPending($batch);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($count > 0 || ! $quietWhenEmpty) {
            $this->info("{$count} evento(s) publicado(s).");
        }

        return self::SUCCESS;
    }

    private function listenForShutdown(): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->running = false);
        pcntl_signal(SIGINT, fn () => $this->running = false);
    }

    private function sleepBetweenRounds(): void
    {
        $deadline = microtime(true) + (float) $this->option('sleep');

        while ($this->running && microtime(true) < $deadline) {
            usleep(100_000);
        }
    }
}
