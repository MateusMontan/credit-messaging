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
  /** Tenta reservar a mensagem; false se ja foi reservada antes. */
  claim(messageId: string): Promise<boolean>;
  release(messageId: string): Promise<void>;
}

export interface AuditRepository {
  save(event: AuditEvent): Promise<void>;
}

export type Outcome = 'ack' | 'nack';
