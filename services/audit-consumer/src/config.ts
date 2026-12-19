export interface Config {
  driver: 'rabbitmq' | 'sns';
  awsEndpoint?: string;
  awsRegion: string;
  sqsQueue: string;
  rabbitmqUrl: string;
  redisUrl: string;
  mongoUrl: string;
  mongoDb: string;
  queue: string;
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  return {
    driver: env.MESSAGING_DRIVER === 'sns' ? 'sns' : 'rabbitmq',
    awsEndpoint: env.AWS_ENDPOINT,
    awsRegion: env.AWS_DEFAULT_REGION ?? 'us-east-1',
    sqsQueue: env.SQS_AUDIT_QUEUE ?? 'audit-q',
    rabbitmqUrl: env.RABBITMQ_URL ?? 'amqp://guest:guest@rabbitmq:5672',
    redisUrl: env.REDIS_URL ?? 'redis://redis:6379',
    mongoUrl: env.MONGO_URL ?? 'mongodb://root:root@mongo:27017',
    mongoDb: env.MONGO_DB ?? 'audit',
    queue: env.AUDIT_QUEUE ?? 'audit.q',
  };
}
