import { AuditMessageProcessor } from './audit-message-processor';
import { jitter } from './jitter';

const MAX_ATTEMPTS = 5;
const DELAYS_MS = [2000, 4000, 8000, 16000];

/** Para onde vai a mensagem que nao deu certo (na pratica, um produtor do topico DLQ). */
export type DeadLetterSink = (value: Buffer, reason: string) => Promise<void>;
export type Sleep = (ms: number) => Promise<void>;

/**
 * A fonte de mensagens da fase 3: le do topico Kafka e entrega ao mesmo AuditMessageProcessor.
 *
 * O Kafka nao tem ack por mensagem, retry nem DLQ: so offsets. Entao aqui o desenho e outro:
 * - o retry acontece EM PROCESSO (ate 2/4/8/16 s, com jitter, como nas fases 1 e 2), segurando a particao;
 * - na 5a falha a mensagem vai para um topico DLQ e o consumer segue (se nao seguisse, uma
 *   mensagem venenosa travaria a particao para sempre);
 * - quando handle() termina sem erro, o kafkajs confirma o offset.
 * Envelope invalido nao e repetido: tentar de novo nao muda o resultado.
 */
export class KafkaAuditConsumer {
  constructor(
    private readonly processor: AuditMessageProcessor,
    private readonly deadLetter: DeadLetterSink,
    private readonly sleep: Sleep = (ms) => new Promise((r) => setTimeout(r, ms)),
    private readonly random: () => number = Math.random,
  ) {}

  async handle(value: Buffer): Promise<void> {
    const envelope = this.parse(value);
    if (!envelope) {
      await this.deadLetter(value, 'envelope invalido');
      return;
    }

    for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
      let outcome: 'ack' | 'nack' = 'nack';
      try {
        outcome = await this.processor.process({
          content: Buffer.from(JSON.stringify(envelope.payload), 'utf8'),
          messageId: envelope.message_id,
          routingKey: envelope.event_type,
          headers: {},
        });
      } catch {
        outcome = 'nack';
      }
      if (outcome === 'ack') return;
      if (attempt < MAX_ATTEMPTS) await this.sleep(jitter(DELAYS_MS[attempt - 1], this.random));
    }
    await this.deadLetter(value, `falhou apos ${MAX_ATTEMPTS} tentativas`);
  }

  private parse(value: Buffer): { message_id: string; event_type: string; payload: unknown } | null {
    try {
      const e = JSON.parse(value.toString('utf8'));
      if (typeof e?.message_id !== 'string' || typeof e?.event_type !== 'string' || e.payload === undefined) {
        return null;
      }
      return e;
    } catch {
      return null;
    }
  }
}
