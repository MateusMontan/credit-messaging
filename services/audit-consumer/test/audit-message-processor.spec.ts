import {
  AuditEvent,
  AuditRepository,
  IdempotencyStore,
  IncomingMessage,
} from '../src/audit.types';
import { AuditMessageProcessor } from '../src/audit-message-processor';

class FakeStore implements IdempotencyStore {
  keys = new Set<string>();
  released: string[] = [];
  done = new Set<string>();
  async isDone(id: string) {
    return this.done.has(id);
  }
  async complete(id: string) {
    this.done.add(id);
  }
  async claim(id: string) {
    if (this.keys.has(id)) return false;
    this.keys.add(id);
    return true;
  }
  async release(id: string) {
    this.keys.delete(id);
    this.released.push(id);
  }
}

class FakeRepo implements AuditRepository {
  saved: AuditEvent[] = [];
  fail = false;
  async save(e: AuditEvent) {
    if (this.fail) throw new Error('mongo fora');
    this.saved.push(e);
  }
}

const msg = (over: Partial<IncomingMessage> = {}): IncomingMessage => ({
  content: Buffer.from(JSON.stringify({ proposal_id: 7 })),
  messageId: 'abc-1',
  routingKey: 'proposta.aprovada',
  headers: { correlation_id: 'corr-9' },
  ...over,
});

describe('AuditMessageProcessor', () => {
  let store: FakeStore;
  let repo: FakeRepo;
  let processor: AuditMessageProcessor;
  const now = new Date('2026-01-01T00:00:00Z');

  beforeEach(() => {
    store = new FakeStore();
    repo = new FakeRepo();
    processor = new AuditMessageProcessor(store, repo, () => now);
  });

  it('grava o evento e responde ack', async () => {
    expect(await processor.process(msg())).toBe('ack');
    expect(repo.saved).toEqual([
      {
        message_id: 'abc-1',
        routing_key: 'proposta.aprovada',
        payload: { proposal_id: 7 },
        received_at: now,
        correlation_id: 'corr-9',
      },
    ]);
  });

  it('correlation_id fica null sem header', async () => {
    await processor.process(msg({ headers: {} }));
    expect(repo.saved[0].correlation_id).toBeNull();
  });

  it('mensagem duplicada: ack sem gravar de novo', async () => {
    await processor.process(msg());
    expect(await processor.process(msg())).toBe('ack');
    expect(repo.saved).toHaveLength(1);
  });

  it('reservada mas nao concluida (o consumer anterior morreu): grava', async () => {
    store.keys.add('abc-1');

    expect(await processor.process(msg())).toBe('ack');
    expect(repo.saved).toHaveLength(1);
    expect(store.done.has('abc-1')).toBe(true);
  });

  it('JSON invalido: nack sem requeue', async () => {
    expect(await processor.process(msg({ content: Buffer.from('{oops') }))).toBe('nack');
    expect(repo.saved).toHaveLength(0);
  });

  it('sem message_id: nack sem requeue', async () => {
    expect(await processor.process(msg({ messageId: undefined }))).toBe('nack');
    expect(repo.saved).toHaveLength(0);
    expect(store.keys.size).toBe(0);
  });

  it('sem header, usa o correlation_id do conteudo (eventos do burnbox)', async () => {
    const content = Buffer.from(JSON.stringify({ ref: 'abc', correlation_id: 'proposta-1042' }));
    await processor.process(msg({ headers: {}, content, routingKey: 'burnbox.segredo.consumido' }));
    expect(repo.saved[0].correlation_id).toBe('proposta-1042');
  });

  it('correlation_id do conteudo que nao e texto e ignorado', async () => {
    for (const content of ['null', '{"correlation_id":null}', '{"correlation_id":{"a":1}}']) {
      store = new FakeStore();
      repo = new FakeRepo();
      processor = new AuditMessageProcessor(store, repo, () => now);
      expect(await processor.process(msg({ headers: {}, content: Buffer.from(content) }))).toBe('ack');
      expect(repo.saved[0].correlation_id).toBeNull();
    }
  });

  it('falha na gravacao: libera a chave e nack', async () => {
    repo.fail = true;
    expect(await processor.process(msg())).toBe('nack');
    expect(store.released).toEqual(['abc-1']);
    expect(store.keys.has('abc-1')).toBe(false);
  });
});
