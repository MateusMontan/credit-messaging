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

    // So e duplicada se foi concluida. Reservada sem concluir pode ser de um consumer que
    // morreu: gravar de novo e seguro, porque o Mongo recusa message_id repetido.
    if (!(await this.store.claim(msg.messageId)) && (await this.store.isDone(msg.messageId))) {
      return 'ack';
    }

    // Nas propostas viria num header; nos eventos do burnbox vem no conteudo.
    const fromPayload = (payload as { correlation_id?: unknown } | null)?.correlation_id;
    const correlation =
      msg.headers?.['correlation_id'] ?? (typeof fromPayload === 'string' ? fromPayload : null);
    try {
      await this.repo.save({
        message_id: msg.messageId,
        routing_key: msg.routingKey,
        payload,
        received_at: this.now(),
        correlation_id: correlation != null ? String(correlation) : null,
      });
      await this.store.complete(msg.messageId);
      return 'ack';
    } catch {
      await this.store.release(msg.messageId);
      return 'nack';
    }
  }
}
