<?php

namespace App\Http\Controllers;

use App\Models\OutboxEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * Aviso do burnbox (https://github.com/MateusMontan/burnbox): um segredo foi criado,
 * lido ou expirou. O aviso vira um evento na outbox e segue o mesmo caminho das
 * propostas ate a auditoria (ADR 0011). Sem BURNBOX_WEBHOOK_SECRET o endpoint nao existe.
 */
class BurnboxWebhookController extends Controller
{
    /** Tipo do burnbox => fim da routing key. */
    private const TYPES = [
        'secret.created' => 'criado',
        'secret.consumed' => 'consumido',
        'secret.exhausted' => 'esgotado',
        'secret.expired' => 'expirado',
    ];

    /** Aviso assinado ha mais tempo que isso (ou no futuro) e recusado. */
    private const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request): Response
    {
        $secret = (string) config('services.burnbox.webhook_secret');

        if ($secret === '') {
            return response(status: 404);
        }

        if (! $this->hasValidSignature($request, $secret)) {
            return response(status: 401);
        }

        $event = json_decode($request->getContent(), true);
        $validator = Validator::make(is_array($event) ? $event : [], [
            'event_id' => ['required', 'uuid'],
            'type' => ['required', 'string', 'in:'.implode(',', array_keys(self::TYPES))],
            'occurred_at' => ['required', 'date'],
            'ref' => ['required', 'string', 'max:64'],
            'correlation_id' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,64}\z/'],
            'views_remaining' => ['required', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return response(status: 422);
        }

        try {
            OutboxEvent::create([
                'message_id' => $event['event_id'],
                'event_type' => 'burnbox.segredo.'.self::TYPES[$event['type']],
                'payload' => [
                    'ref' => $event['ref'],
                    'correlation_id' => $event['correlation_id'] ?? null,
                    'views_remaining' => $event['views_remaining'],
                    'occurred_at' => $event['occurred_at'],
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            // o burnbox entrega pelo menos uma vez: repeticao e sucesso
        }

        return response()->noContent();
    }

    /** "t=<unix>,v1=<hex>": HMAC-SHA256 de "t.corpo_cru". */
    private function hasValidSignature(Request $request, string $secret): bool
    {
        if (! preg_match('/\At=(\d{1,12}),v1=([0-9a-f]{64})\z/', (string) $request->header('X-Burnbox-Signature'), $parts)) {
            return false;
        }

        [, $timestamp, $received] = $parts;

        if (abs(now()->timestamp - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $received);
    }
}
