<?php

namespace App\Models;

use App\Enums\Plan;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Commande d'abonnement payée en ligne. Le montant est calculé par le serveur et figé ici ; le forfait
 * n'est activé que par SettleOrder, après vérification du paiement chez Mercy Pay.
 *
 * @property Plan $plan
 * @property string $billing monthly ou annual
 * @property int $amount
 * @property string $status
 * @property bool $livemode
 * @property string|null $checkout_session
 * @property CarbonImmutable|null $expires_at
 */
#[Fillable([
    'company_id', 'user_id', 'plan', 'billing', 'extra_packs', 'supervisor_packs', 'commercial_packs', 'amount', 'currency', 'details',
    'status', 'livemode', 'checkout_session', 'checkout_url', 'payment_reference', 'failure_code', 'expires_at',
    'paid_at', 'subscription_payment_id',
])]
class SubscriptionOrder extends Model
{
    use BelongsToCompany;
    use HasPublicUuid;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    /** Session de paiement jamais ouverte. */
    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    /** Payée, mais quelque chose ne correspond pas : décision humaine. */
    public const REVIEW = 'review';

    /** « À vérifier » réglée à la main par un administrateur. */
    public const RESOLVED = 'resolved';

    public const LABELS = [
        self::PAID => 'Payée',
        self::PENDING => 'En attente',
        self::REVIEW => 'À vérifier',
        self::FAILED => 'Non ouverte',
        self::EXPIRED => 'Expirée',
        self::RESOLVED => 'Traitée',
    ];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return [
            'plan' => Plan::class,
            'extra_packs' => 'integer',
            'supervisor_packs' => 'integer',
            'commercial_packs' => 'integer',
            'amount' => 'integer',
            'details' => 'array',
            'livemode' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function months(): int
    {
        return $this->billing === 'annual' ? 12 : 1;
    }

    /**
     * @return BelongsTo<SubscriptionPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
