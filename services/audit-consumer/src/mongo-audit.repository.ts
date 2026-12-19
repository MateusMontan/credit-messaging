import { Collection, MongoClient } from 'mongodb';
import { AuditEvent, AuditRepository } from './audit.types';

export class MongoAuditRepository implements AuditRepository {
  private constructor(private readonly col: Collection<AuditEvent>) {}

  static async create(client: MongoClient, db: string): Promise<MongoAuditRepository> {
    const col = client.db(db).collection<AuditEvent>('audit_events');
    await col.createIndex({ message_id: 1 }, { unique: true });
    return new MongoAuditRepository(col);
  }

  async save(event: AuditEvent): Promise<void> {
    try {
      await this.col.insertOne({ ...event });
    } catch (e: any) {
      if (e?.code === 11000) return; // ja gravado (rede de seguranca): trata como sucesso
      throw e;
    }
  }
}
