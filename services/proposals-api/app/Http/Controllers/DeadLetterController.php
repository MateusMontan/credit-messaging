<?php

namespace App\Http\Controllers;

use App\Messaging\RabbitMq\DeadLetterReprocessor;
use App\Messaging\RabbitMq\Topology;
use Illuminate\Http\JsonResponse;

class DeadLetterController extends Controller
{
    public function reprocess(string $queue, DeadLetterReprocessor $reprocessor): JsonResponse
    {
        if (! in_array($queue, Topology::queues(), true)) {
            return response()->json(['message' => "Fila desconhecida: {$queue}"], 404);
        }

        return response()->json([
            'queue' => $queue,
            'reprocessed' => $reprocessor->reprocess($queue, 100),
        ]);
    }
}
