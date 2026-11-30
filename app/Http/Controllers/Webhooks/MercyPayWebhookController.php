<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMercyPayEvent;
use App\Models\PaymentWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Enregistre l'événement et répond tout de suite (10 s au plus) ; le traitement se fait en file d'attente. */
class MercyPayWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:80'],
            'type' => ['required', 'string', 'max:60'],
            'livemode' => ['required', 'boolean'],
            'data' => ['nullable', 'array'],
        ]);

        $event = PaymentWebhookEvent::firstOrCreate(['event_id' => $data['id']], [
            'type' => $data['type'], 'livemode' => $data['livemode'], 'payload' => $request->json()->all(),
        ]);

        // Renvoi d'un événement jamais traité jusqu'au bout : on reprend ; sinon c'est un doublon
        if (in_array($event->status ?? 'received', ['received', 'failed'], true)) {
            ProcessMercyPayEvent::dispatch($event->id);
        }

        return response()->json(['received' => true]);
    }
}
