import {
  ChangeMessageVisibilityCommand,
  DeleteMessageCommand,
  Message,
  ReceiveMessageCommand,
} from '@aws-sdk/client-sqs';
import { AuditMessageProcessor } from './audit-message-processor';
import { jitter } from './jitter';

/** O que o consumer precisa do cliente SQS (facilita trocar por um fake nos testes). */
export interface SqsLike {
  send(command: any): Promise<any>;
}

const MAX_ATTEMPTS = 5;

/**
 * A fonte de mensagens da fase 2: le da fila SQS e entrega ao mesmo AuditMessageProcessor.
 * - ack  -> DeleteMessage
 * - nack -> ChangeMessageVisibility com backoff pela tentativa; na 5a o SQS leva para a DLQ
 *   (redrive policy da fila). Mensagem invalida tambem passa pelas 5 tentativas antes da DLQ.
 */
export class SqsAuditConsumer {
  constructor(
    private readonly sqs: SqsLike,
    private readonly queueUrl: string,
    private readonly processor: AuditMessageProcessor,
    private readonly delaysSeconds: number[] = [2, 4, 8, 16],
    private readonly random: () => number = Math.random,
  ) {}

  /** Uma rodada de long polling; devolve quantas mensagens tratou. */
  async poll(waitSeconds = 1): Promise<number> {
    const result = await this.sqs.send(
      new ReceiveMessageCommand({
        QueueUrl: this.queueUrl,
        MaxNumberOfMessages: 1,
        WaitTimeSeconds: waitSeconds,
        MessageSystemAttributeNames: ['ApproximateReceiveCount'],
        MessageAttributeNames: ['All'],
      }),
    );
    const messages: Message[] = result.Messages ?? [];
    for (const message of messages) await this.handle(message);
    return messages.length;
  }

  async handle(message: Message): Promise<void> {
    const attrs = message.MessageAttributes ?? {};
    let outcome: 'ack' | 'nack' = 'nack';
    try {
      outcome = await this.processor.process({
        content: Buffer.from(message.Body ?? '', 'utf8'),
        messageId: attrs['message_id']?.StringValue,
        routingKey: attrs['event_type']?.StringValue ?? '',
        headers: {},
      });
    } catch {
      outcome = 'nack';
    }

    if (outcome === 'ack') {
      await this.sqs.send(
        new DeleteMessageCommand({ QueueUrl: this.queueUrl, ReceiptHandle: message.ReceiptHandle }),
      );
      return;
    }

    const failures = Number(message.Attributes?.['ApproximateReceiveCount'] ?? 1);
    // na 5a falha volta ja: a proxima recepcao estoura o maxReceiveCount e o SQS a leva para a DLQ
    const delay =
      failures >= MAX_ATTEMPTS
        ? 0
        : jitter(
            this.delaysSeconds[failures - 1] ?? this.delaysSeconds[this.delaysSeconds.length - 1],
            this.random,
          );
    await this.sqs.send(
      new ChangeMessageVisibilityCommand({
        QueueUrl: this.queueUrl,
        ReceiptHandle: message.ReceiptHandle,
        VisibilityTimeout: delay,
      }),
    );
  }
}
