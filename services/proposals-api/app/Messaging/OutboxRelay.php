<?php

namespace App\Messaging;

use App\Contracts\EventPublisher;
use App\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;

class OutboxRelay
{
    public function __construct(private readonly EventPublisher $publisher) {}

    /**
     * Publica ate $batchSize eventos pendentes e devolve quantos foram publicados.
     *
     * Cada evento tem a sua propria transacao: o lock dura so o tempo de publicar
     * uma mensagem, e uma falha no meio do lote nao desfaz o que ja foi confirmado.
     * SKIP LOCKED deixa varios relays rodarem juntos sem pegar o mesmo evento.
     * Se o processo cair entre publicar e marcar, o evento sai de novo
     * (at-least-once), e por isso o consumer precisa ser idempotente.
     */
    public function publishPending(int $batchSize = 100): int
    {
        $published = 0;

        while ($published < $batchSize) {
            $sent = DB::transaction(function (): bool {
                $event = OutboxEvent::whereNull('published_at')
                    ->orderBy('id')
                    ->lock('for update skip locked')
                    ->first();

                if ($event === null) {
                    return false;
                }

                $this->publisher->publish($event->event_type, $event->payload, $event->message_id);

                $event->forceFill(['published_at' => now()])->save();

                return true;
            });

            if (! $sent) {
                break;
            }

            $published++;
        }

        return $published;
    }
}
