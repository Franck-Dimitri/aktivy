<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Événement reçu de Mercy Pay, enregistré une seule fois (event_id unique).
 *
 * @property string $type
 * @property bool $livemode
 * @property array<string, mixed> $payload
 * @property string $status received, processed, ignored ou failed
 */
#[Fillable(['event_id', 'type', 'livemode', 'payload', 'status', 'note', 'processed_at'])]
class PaymentWebhookEvent extends Model
{
    protected function casts(): array
    {
        return ['livemode' => 'boolean', 'payload' => 'array', 'processed_at' => 'immutable_datetime'];
    }
}
