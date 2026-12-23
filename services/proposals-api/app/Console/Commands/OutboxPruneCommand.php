<?php

namespace App\Console\Commands;

use App\Models\OutboxEvent;
use Illuminate\Console\Command;

class OutboxPruneCommand extends Command
{
    protected $signature = 'outbox:prune
        {--days=7 : Mantem os eventos publicados nos ultimos N dias}
        {--batch=1000 : Linhas apagadas por comando DELETE}';

    protected $description = 'Apaga da outbox os eventos ja publicados e antigos (os pendentes ficam)';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($days === false || $batch === false) {
            $this->error('--days e --batch precisam ser inteiros maiores que zero.');

            return self::FAILURE;
        }

        $limit = now()->subDays($days);
        $total = 0;

        // em lotes, para nao segurar lock numa tabela em que o relay esta trabalhando.
        // Pendentes tem published_at NULL e nunca casam com o "<".
        do {
            $deleted = OutboxEvent::where('published_at', '<', $limit)->limit($batch)->delete();
            $total += $deleted;
        } while ($deleted === $batch);

        $this->info("{$total} evento(s) removido(s).");

        return self::SUCCESS;
    }
}
