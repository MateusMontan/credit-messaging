import 'reflect-metadata';
import { NestFactory } from '@nestjs/core';
import { AppModule } from './app.module';
import { AuditConsumerService } from './audit-consumer.service';

async function bootstrap() {
  // Sem servidor HTTP: so um application context (worker).
  const app = await NestFactory.createApplicationContext(AppModule);
  app.enableShutdownHooks(); // SIGTERM/SIGINT -> onApplicationShutdown
  await app.get(AuditConsumerService).run();
  await app.close();
}

bootstrap().catch((e) => {
  console.error(e);
  process.exit(1);
});
