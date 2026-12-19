import { AuditRepository, IdempotencyStore, IncomingMessage, Outcome } from './audit.types';

/** Logica de uma mensagem, sem depender do broker (testavel com fakes). */
export class AuditMessageProcessor {
  constructor(
    private readonly store: IdempotencyStore,
    private readonly repo: AuditRepository,
    private readonly now: () => Date = () => new Date(),
  ) {}

  async process(msg: IncomingMessage): Promise<Outcome> {
    let payload: unknown;
    try {
      payload = JSON.parse(msg.content.toString('utf8'));
    } catch {
      return 'nack'; // JSON invalido -> DLQ
    }
    if (!msg.messageId) return 'nack';

    if (!(await this.store.claim(msg.messageId))) return 'ack'; // duplicada

    const correlation = msg.headers?.['correlation_id'];
    try {
      await this.repo.save({
        message_id: msg.messageId,
        routing_key: msg.routingKey,
        payload,
        received_at: this.now(),
        correlation_id: correlation != null ? String(correlation) : null,
      });
      return 'ack';
    } catch {
      await this.store.release(msg.messageId);
      return 'nack';
    }
  }
}
