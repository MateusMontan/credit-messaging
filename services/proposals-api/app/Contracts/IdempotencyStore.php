<?php

namespace App\Contracts;

/**
 * Guarda o estado das mensagens tratadas: reservada ("fazendo") ou concluida ("feito").
 * Quem implementa precisa garantir que claim() seja atomico: so um chamador vence a disputa.
 */
interface IdempotencyStore
{
    /** Reserva a chave como "fazendo". Devolve false se ela ja existe, em qualquer estado. */
    public function claim(string $key, int $ttlSeconds): bool;

    /** Marca a chave como "feito". */
    public function complete(string $key, int $ttlSeconds): void;

    public function isDone(string $key): bool;

    public function release(string $key): void;
}
