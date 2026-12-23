import { AuditMessageProcessor } from '../src/audit-message-processor';
import { AuditEvent, AuditRepository, IdempotencyStore } from '../src/audit.types';
import { KafkaAuditConsumer } from '../src/kafka-audit-consumer';

class MemoryStore implements IdempotencyStore {
  private ids = new Set<string>();
  private done = new Set<string>();
  async isDone(id: string) {
    return this.done.has(id);
  }
  async complete(id: string) {
    this.done.add(id);
  }
  async claim(id: string) {
    if (this.ids.has(id)) return false;
    this.ids.add(id);
    return true;
  }
  async release(id: string) {
    this.ids.delete(id);
  }
}

class MemoryRepo implements AuditRepository {
  saved: AuditEvent[] = [];
  failTimes = 0;
  async save(event: AuditEvent) {
    if (this.failTimes > 0) {
      this.failTimes--;
      throw new Error('mongo fora do ar');
    }
    this.saved.push(event);
  }
}

const envelope = (over: Record<string, unknown> = {}) =>
  Buffer.from(
    JSON.stringify({ message_id: 'm-1', event_type: 'proposta.aprovada', payload: { proposal_id: 7 }, ...over }),
  );

function setup() {
  const repo = new MemoryRepo();
  const dlq: { value: Buffer; reason: string }[] = [];
  const sleeps: number[] = [];
  const consumer = new KafkaAuditConsumer(
    new AuditMessageProcessor(new MemoryStore(), repo),
    async (value, reason) => {
      dlq.push({ value, reason });
    },
    async (ms) => {
      sleeps.push(ms);
    },
    () => 0, // sem jitter: os testes veem o atraso cheio
  );
  return { repo, dlq, sleeps, consumer };
}

describe('KafkaAuditConsumer', () => {
  it('desembrulha o envelope e grava o evento de auditoria', async () => {
    const { repo, consumer } = setup();

    await consumer.handle(envelope());

    expect(repo.saved).toHaveLength(1);
    expect(repo.saved[0]).toMatchObject({
      message_id: 'm-1',
      routing_key: 'proposta.aprovada',
      payload: { proposal_id: 7 },
    });
  });

  it('a mesma mensagem lida duas vezes (replay) grava uma vez so', async () => {
    const { repo, consumer } = setup();

    await consumer.handle(envelope());
    await consumer.handle(envelope());

    expect(repo.saved).toHaveLength(1);
  });

  it('tenta de novo com backoff e grava quando o Mongo volta', async () => {
    const { repo, dlq, sleeps, consumer } = setup();
    repo.failTimes = 2;

    await consumer.handle(envelope());

    expect(repo.saved).toHaveLength(1);
    expect(sleeps).toEqual([2000, 4000]);
    expect(dlq).toHaveLength(0);
  });

  it('depois de 5 tentativas manda para o topico DLQ e segue (nao trava a particao)', async () => {
    const { repo, dlq, sleeps, consumer } = setup();
    repo.failTimes = 99;

    await consumer.handle(envelope());

    expect(sleeps).toEqual([2000, 4000, 8000, 16000]);
    expect(dlq).toHaveLength(1);
    expect(dlq[0].reason).toBe('falhou apos 5 tentativas');
    expect(dlq[0].value.toString()).toContain('m-1');
  });

  it('envelope invalido vai direto para a DLQ, sem retry (repetir nao conserta)', async () => {
    const { dlq, sleeps, consumer } = setup();

    await consumer.handle(Buffer.from('isso nao e json'));
    await consumer.handle(envelope({ message_id: undefined }));

    expect(sleeps).toEqual([]);
    expect(dlq.map((d) => d.reason)).toEqual(['envelope invalido', 'envelope invalido']);
  });
});
