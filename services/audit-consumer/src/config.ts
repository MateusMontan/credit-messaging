export interface Config {
  rabbitmqUrl: string;
  redisUrl: string;
  mongoUrl: string;
  mongoDb: string;
  queue: string;
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  return {
    rabbitmqUrl: env.RABBITMQ_URL ?? 'amqp://guest:guest@rabbitmq:5672',
    redisUrl: env.REDIS_URL ?? 'redis://redis:6379',
    mongoUrl: env.MONGO_URL ?? 'mongodb://root:root@mongo:27017',
    mongoDb: env.MONGO_DB ?? 'audit',
    queue: env.AUDIT_QUEUE ?? 'audit.q',
  };
}
