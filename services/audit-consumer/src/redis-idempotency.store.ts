import Redis from 'ioredis';
import { IdempotencyStore } from './audit.types';

const TTL_SECONDS = 86400;

/** Mesmo formato do consumer PHP: idempotency:<consumer>:<message_id>. */
export function idempotencyKey(consumer: string, messageId: string): string {
  return `idempotency:${consumer}:${messageId}`;
}

export class RedisIdempotencyStore implements IdempotencyStore {
  constructor(private readonly redis: Redis, private readonly consumer = 'audit') {}

  async claim(messageId: string): Promise<boolean> {
    const r = await this.redis.set(idempotencyKey(this.consumer, messageId), '1', 'EX', TTL_SECONDS, 'NX');
    return r === 'OK';
  }

  async release(messageId: string): Promise<void> {
    await this.redis.del(idempotencyKey(this.consumer, messageId));
  }
}
