<?php

namespace App\Notifications;

use App\Models\PurchaseOrder;
use App\Support\Orders\PurchaseOrderPdf;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Un bon de commande arrive chez les responsables du site : cloche, push, et e-mail avec le PDF joint.
 */
class PurchaseOrderSent extends AppNotification
{
    public function __construct(private PurchaseOrder $order) {}

    public function kind(): string
    {
        return 'order';
    }

    public function title(): string
    {
        $site = $this->order->site->name ?? 'un point de vente';

        return match (true) {
            $this->order->is_automatic => 'Bon de commande automatique',
            $this->order->is_paper => 'Photo d’un bon de commande papier',
            default => 'Nouveau bon de commande',
        }." · {$site}";
    }

    public function body(): string
    {
        $lines = $this->order->lines->where('quantity', '>', 0);
        if ($this->order->is_paper) {
            return "{$this->order->number}, par ".($this->order->agent->name ?? 'une hôtesse').". Les quantités sont sur la photo. À livrer avant le {$this->order->due_on?->format('d/m/Y')}.";
        }

        $by = $this->order->is_automatic ? 'sans réponse de l’hôtesse' : 'par '.($this->order->agent->name ?? 'une hôtesse');

        return "{$this->order->number}, {$by} : {$lines->count()} produit".($lines->count() > 1 ? 's' : '').", {$lines->sum('quantity')} unités. À livrer avant le {$this->order->due_on?->format('d/m/Y')}.";
    }

    protected function mailItems(): array
    {
        return $this->order->lines->where('quantity', '>', 0)
            ->map(fn ($l) => "{$l->product_name} : {$l->quantity} {$l->unit} (stock : {$l->stock})")
            ->values()
            ->all();
    }

    protected function actionLabel(): string
    {
        return 'Voir le bon de commande';
    }

    protected function route(): array
    {
        return ['purchase-orders.index'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return parent::toMail($notifiable)->attachData(
            PurchaseOrderPdf::render($this->order),
            PurchaseOrderPdf::filename($this->order),
            ['mime' => 'application/pdf'],
        );
    }
}
