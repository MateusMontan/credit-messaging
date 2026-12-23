import Redis from 'ioredis';
import { IdempotencyStore } from './audit.types';

const DONE_TTL_SECONDS = 86400;
const PROCESSING_SECONDS = 10;

/** Mesmo formato do consumer PHP: idempotency:<consumer>:<message_id>. */
export function idempotencyKey(consumer: string, messageId: string): string {
  return `idempotency:${consumer}:${messageId}`;
}

export class RedisIdempotencyStore implements IdempotencyStore {
  constructor(private readonly redis: Redis, private readonly consumer = 'audit') {}

  async claim(messageId: string): Promise<boolean> {
    const r = await this.redis.set(idempotencyKey(this.consumer, messageId), 'processing', 'EX', PROCESSING_SECONDS, 'NX');
    return r === 'OK';
  }

  async isDone(messageId: string): Promise<boolean> {
    const value = await this.redis.get(idempotencyKey(this.consumer, messageId));
    return value !== null && value !== 'processing';
  }

  async complete(messageId: string): Promise<void> {
    await this.redis.set(idempotencyKey(this.consumer, messageId), 'done', 'EX', DONE_TTL_SECONDS);
  }

  async release(messageId: string): Promise<void> {
    await this.redis.del(idempotencyKey(this.consumer, messageId));
  }
}
