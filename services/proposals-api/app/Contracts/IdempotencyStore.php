<?php

namespace App\Contracts;

/**
 * Guarda as chaves de mensagens ja tratadas. Quem implementa precisa
 * garantir que claim() seja atomico: so um chamador vence a disputa.
 */
interface IdempotencyStore
{
    /** Reserva a chave. Devolve false se alguem ja a reservou. */
    public function claim(string $key, int $ttlSeconds): bool;

    public function release(string $key): void;
}
