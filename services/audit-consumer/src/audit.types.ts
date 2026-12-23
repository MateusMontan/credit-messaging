export interface IncomingMessage {
  content: Buffer;
  messageId?: string;
  routingKey: string;
  headers: Record<string, unknown>;
}

export interface AuditEvent {
  message_id: string;
  routing_key: string;
  payload: unknown;
  received_at: Date;
  correlation_id: string | null;
}

export interface IdempotencyStore {
  /** Tenta reservar a mensagem por pouco tempo; false se ela ja tem reserva ou foi concluida. */
  claim(messageId: string): Promise<boolean>;
  isDone(messageId: string): Promise<boolean>;
  complete(messageId: string): Promise<void>;
  release(messageId: string): Promise<void>;
}

export interface AuditRepository {
  save(event: AuditEvent): Promise<void>;
}

export type Outcome = 'ack' | 'nack';
