<?php

return [
    /*
     * Broker usado por API, relay e consumers: "rabbitmq" (fase 1) ou "sns" (fase 2, SNS + SQS).
     * E a unica coisa que muda para trocar de broker.
     */
    'driver' => env('MESSAGING_DRIVER', 'rabbitmq'),

    'sns' => [
        'endpoint' => env('AWS_ENDPOINT', 'http://localstack:4566'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        'key' => env('AWS_ACCESS_KEY_ID', 'test'),
        'secret' => env('AWS_SECRET_ACCESS_KEY', 'test'),
        'topic' => env('SNS_TOPIC', 'proposals'),
        // prefixo dos nomes de fila e topico (os testes usam "it-" para nao mexer nos de desenvolvimento)
        'prefix' => env('SNS_PREFIX', ''),
    ],
];
