<?php

namespace App\Messaging\Sns;

use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;

/** Cria os clientes da AWS a partir de config/messaging.php (em desenvolvimento, apontam para o LocalStack). */
final class AwsClients
{
    public static function sns(): SnsClient
    {
        return new SnsClient(self::options());
    }

    public static function sqs(): SqsClient
    {
        return new SqsClient(self::options());
    }

    /** @return array<string, mixed> */
    private static function options(): array
    {
        $config = config('messaging.sns');

        $options = [
            'version' => 'latest',
            'region' => $config['region'],
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
        ];

        if (! empty($config['endpoint'])) {
            $options['endpoint'] = $config['endpoint'];
        }

        return $options;
    }
}
