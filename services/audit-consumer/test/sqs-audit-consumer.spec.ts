import {
  ChangeMessageVisibilityCommand,
  DeleteMessageCommand,
  Message,
} from '@aws-sdk/client-sqs';
import { AuditMessageProcessor } from '../src/audit-message-processor';
import { AuditEvent, AuditRepository, IdempotencyStore } from '../src/audit.types';
import { SqsAuditConsumer } from '../src/sqs-audit-consumer';

class FakeSqs {
  commands: any[] = [];
  async send(command: any) {
    this.commands.push(command);
    return {};
  }
}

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
  fail = false;
  async save(event: AuditEvent) {
    if (this.fail) throw new Error('mongo fora do ar');
    this.saved.push(event);
  }
}

function message(over: Partial<Message> = {}, count = '1'): Message {
  return {
    Body: '{"proposal_id":7}',
    ReceiptHandle: 'rh-1',
    Attributes: { ApproximateReceiveCount: count },
    MessageAttributes: {
      message_id: { DataType: 'String', StringValue: 'm-1' },
      event_type: { DataType: 'String', StringValue: 'proposta.aprovada' },
    },
    ...over,
  };
}

describe('SqsAuditConsumer', () => {
  let sqs: FakeSqs;
  let repo: MemoryRepo;
  let consumer: SqsAuditConsumer;

  beforeEach(() => {
    sqs = new FakeSqs();
    repo = new MemoryRepo();
    consumer = new SqsAuditConsumer(
      sqs as any,
      'http://queue/audit-q',
      new AuditMessageProcessor(new MemoryStore(), repo),
      undefined,
      () => 0, // sem jitter: os testes veem o atraso cheio
    );
  });

  it('grava o evento com o tipo como routing key e apaga a mensagem', async () => {
    await consumer.handle(message());

    expect(repo.saved).toHaveLength(1);
    expect(repo.saved[0].message_id).toBe('m-1');
    expect(repo.saved[0].routing_key).toBe('proposta.aprovada');
    expect(repo.saved[0].payload).toEqual({ proposal_id: 7 });
    expect(sqs.commands[0]).toBeInstanceOf(DeleteMessageCommand);
    expect(sqs.commands[0].input.ReceiptHandle).toBe('rh-1');
  });

  it('mensagem duplicada e apagada sem gravar de novo', async () => {
    await consumer.handle(message());
    await consumer.handle(message({ ReceiptHandle: 'rh-2' }));

    expect(repo.saved).toHaveLength(1);
    expect(sqs.commands.filter((c) => c instanceof DeleteMessageCommand)).toHaveLength(2);
  });

  it('falha ao gravar adia a mensagem com backoff pela tentativa', async () => {
    repo.fail = true;

    await consumer.handle(message({}, '2'));

    expect(sqs.commands).toHaveLength(1);
    expect(sqs.commands[0]).toBeInstanceOf(ChangeMessageVisibilityCommand);
    expect(sqs.commands[0].input.VisibilityTimeout).toBe(4);
  });

  it('na quinta tentativa devolve a mensagem na hora para o SQS leva-la a DLQ', async () => {
    repo.fail = true;

    await consumer.handle(message({}, '5'));

    expect(sqs.commands[0].input.VisibilityTimeout).toBe(0);
  });

  it('mensagem sem message_id nunca e gravada', async () => {
    await consumer.handle(message({ MessageAttributes: {} }));

    expect(repo.saved).toHaveLength(0);
    expect(sqs.commands[0]).toBeInstanceOf(ChangeMessageVisibilityCommand);
  });
});
