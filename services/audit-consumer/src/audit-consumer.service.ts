import { Injectable, Logger, OnApplicationShutdown } from '@nestjs/common';
import { GetQueueUrlCommand, SQSClient } from '@aws-sdk/client-sqs';
import * as amqp from 'amqplib';
import Redis from 'ioredis';
import { MongoClient } from 'mongodb';
import { AuditMessageProcessor } from './audit-message-processor';
import { loadConfig } from './config';
import { MongoAuditRepository } from './mongo-audit.repository';
import { RedisIdempotencyStore } from './redis-idempotency.store';
import { SqsAuditConsumer } from './sqs-audit-consumer';

const RETRY_DELAY_MS = 5000;

@Injectable()
export class AuditConsumerService implements OnApplicationShutdown {
  private readonly log = new Logger(AuditConsumerService.name);
  private readonly cfg = loadConfig();
  private stopping = false;
  private redis?: Redis;
  private mongo?: MongoClient;
  private conn?: any;
  private channel?: any;
  private wake?: () => void;

  /** Roda ate o shutdown; reconecta ao RabbitMQ com espera fixa entre tentativas. */
  async run(): Promise<void> {
    this.redis = new Redis(this.cfg.redisUrl, { maxRetriesPerRequest: null });
    this.mongo = new MongoClient(this.cfg.mongoUrl);
    await this.mongo.connect();
    const repo = await MongoAuditRepository.create(this.mongo, this.cfg.mongoDb);
    const processor = new AuditMessageProcessor(new RedisIdempotencyStore(this.redis), repo);

    if (this.cfg.driver === 'sns') {
      await this.consumeFromSqs(processor);
      return;
    }

    while (!this.stopping) {
      try {
        await this.consumeUntilClosed(processor);
      } catch (e) {
        this.log.error(`Falha na conexao com RabbitMQ: ${(e as Error).message}`);
      }
      if (this.stopping) break;
      this.log.warn(`Reconectando em ${RETRY_DELAY_MS}ms...`);
      await new Promise<void>((r) => {
        const t = setTimeout(r, RETRY_DELAY_MS);
        this.wake = () => { clearTimeout(t); r(); };
      });
    }
  }

  /** Fase 2: long polling no SQS ate o shutdown; erros de rede so esperam e tentam de novo. */
  private async consumeFromSqs(processor: AuditMessageProcessor): Promise<void> {
    const sqs = new SQSClient({
      region: this.cfg.awsRegion,
      endpoint: this.cfg.awsEndpoint,
      credentials: {
        accessKeyId: process.env.AWS_ACCESS_KEY_ID ?? 'test',
        secretAccessKey: process.env.AWS_SECRET_ACCESS_KEY ?? 'test',
      },
    });
    let consumer: SqsAuditConsumer | undefined;

    while (!this.stopping) {
      try {
        if (!consumer) {
          // Topologia vem do `php artisan sns:setup`; aqui so descobrimos a URL da fila.
          const { QueueUrl } = await sqs.send(new GetQueueUrlCommand({ QueueName: this.cfg.sqsQueue }));
          consumer = new SqsAuditConsumer(sqs, QueueUrl!, processor);
          this.log.log(`Consumindo SQS ${this.cfg.sqsQueue}`);
        }
        await consumer.poll();
      } catch (e) {
        this.log.error(`Falha no SQS: ${(e as Error).message}`);
        await new Promise<void>((r) => {
          const t = setTimeout(r, RETRY_DELAY_MS);
          this.wake = () => { clearTimeout(t); r(); };
        });
      }
    }
  }

  private async consumeUntilClosed(processor: AuditMessageProcessor): Promise<void> {
    this.conn = await amqp.connect(this.cfg.rabbitmqUrl);
    const closed = new Promise<void>((resolve) => {
      this.conn.on('close', () => resolve());
      this.conn.on('error', (e: Error) => this.log.error(`Conexao: ${e.message}`));
    });
    this.channel = await this.conn.createChannel();
    // Topologia vem do `php artisan rabbitmq:setup`; aqui so verificamos (passive).
    await this.channel.checkQueue(this.cfg.queue);
    await this.channel.prefetch(1);
    await this.channel.consume(this.cfg.queue, async (m: amqp.ConsumeMessage | null) => {
      if (!m) return;
      let outcome: 'ack' | 'nack' = 'nack';
      try {
        outcome = await processor.process({
          content: m.content,
          messageId: m.properties.messageId,
          routingKey: m.fields.routingKey,
          headers: m.properties.headers ?? {},
        });
      } catch (e) {
        this.log.error(`Erro inesperado: ${(e as Error).message}`);
      }
      if (outcome === 'ack') this.channel.ack(m);
      else this.channel.nack(m, false, false);
    });
    this.log.log(`Consumindo ${this.cfg.queue}`);
    await closed;
  }

  async onApplicationShutdown(): Promise<void> {
    this.stopping = true;
    this.wake?.();
    await this.channel?.close().catch(() => undefined);
    await this.conn?.close().catch(() => undefined);
    await this.mongo?.close().catch(() => undefined);
    this.redis?.disconnect();
  }
}
