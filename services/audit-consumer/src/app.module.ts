import { Module } from '@nestjs/common';
import { AuditConsumerService } from './audit-consumer.service';

@Module({ providers: [AuditConsumerService] })
export class AppModule {}
