<?php

namespace App\Http\Controllers\Commercial;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Middleware\HandleBackgroundSync;
use App\Models\Affectation;
use App\Models\ControlVisit;
use App\Models\HostessControl;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\StockCountLine;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use App\Support\Orders\PurchaseOrders;
use App\Support\Stock\CommercialCount;
use App\Support\Terrain\OfflineTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Visite de contrôle : arrivée, fiches des hôtesses, départ. Chaque action porte l'identifiant choisi par
 * le téléphone : renvoyée après une coupure, elle n'est enregistrée qu'une fois.
 */
class ControlVisitController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'site_id' => ['required', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'checked_in_at' => ['nullable', 'date'],
        ]);
        $uuid = strtolower($data['uuid']);

        $known = ControlVisit::withoutGlobalScope('company')->where('uuid', $uuid)->first();
        abort_if($known && $known->user_id !== $user->id, 409);
        if ($known) {
            return $this->done($request, $known);
        }

        abort_unless($user->managesSite((int) $data['site_id']), 403, 'Ce point de vente n’est pas dans votre portefeuille.');
        $site = Site::findOrFail($data['site_id']);
        [$at, $offline] = OfflineTime::resolve($data['checked_in_at'] ?? null, 'checked_in_at', sameDay: true);

        $visit = DB::transaction(function () use ($user, $data, $site, $at, $offline, $uuid) {
            // Double envoi : une seule visite en cours par commercial
            DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');

            foreach (ControlVisit::where('user_id', $user->id)->where('status', 'in_progress')->get() as $open) {
                if ($open->checked_in_at->isSameDay($at)) {
                    throw ValidationException::withMessages(['visit' => 'Terminez d’abord votre visite en cours.']);
                }
                // Visite d'un autre jour jamais terminée
                $open->update(['status' => 'incomplete']);
            }

            $located = isset($data['latitude'], $data['longitude']);
            $visit = new ControlVisit([
                'company_id' => $user->company_id,
                'site_id' => $site->id,
                'user_id' => $user->id,
                'checked_in_at' => $at,
                'synced_at' => $offline ? now() : null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'distance_m' => $located ? $site->distanceTo((float) $data['latitude'], (float) $data['longitude']) : null,
                'accuracy_m' => $located && isset($data['accuracy']) ? (int) round((float) $data['accuracy']) : null,
            ]);
            $visit->uuid = $uuid;
            $visit->save();

            return $visit;
        });

        return $this->done($request, $visit, 'Visite démarrée.');
    }

    public function sheet(Request $request, ControlVisit $visit): RedirectResponse
    {
        $this->own($request, $visit);
        $absent = $request->input('presence') === 'absent';
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'hostess_id' => ['required', 'integer'],
            'presence' => ['required', Rule::in(HostessControl::PRESENCES)],
            'outfit_ok' => [$absent ? 'nullable' : 'required', 'boolean'],
            'shelf_ok' => [$absent ? 'nullable' : 'required', 'boolean'],
            'rating' => [$absent ? 'nullable' : 'required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
            'photo' => [$absent ? 'nullable' : 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=6000,max_height=6000'],
        ], ['photo.required' => 'Prenez une photo du rayon.', 'rating.required' => 'Donnez une note sur 5.']);
        $uuid = strtolower($data['uuid']);

        // Déjà reçue : la réponse s'était perdue
        if ($visit->controls()->where('uuid', $uuid)->exists()) {
            return $this->done($request, $visit);
        }

        abort_unless($this->worksHere((int) $data['hostess_id'], $visit), 422, 'Cette hôtesse n’était pas affectée à ce point de vente.');

        $path = isset($data['photo']) ? $data['photo']->store("control-photos/{$visit->company_id}", 'local') : null;
        $old = null;
        $before = null;
        $control = DB::transaction(function () use ($visit, $data, $absent, $path, $uuid, &$old, &$before) {
            $control = $visit->controls()->firstOrNew(['hostess_id' => $data['hostess_id']]);
            $old = $control->photo_path;
            $before = $control->exists ? $control->replicate() : null;
            $control->fill([
                'company_id' => $visit->company_id,
                'site_id' => $visit->site_id,
                'user_id' => $visit->user_id,
                'presence' => $data['presence'],
                'outfit_ok' => $absent ? null : $data['outfit_ok'],
                'shelf_ok' => $absent ? null : $data['shelf_ok'],
                'rating' => $absent ? null : $data['rating'],
                'comment' => $data['comment'] ?? null,
                'photo_path' => $path,
            ]);
            $control->uuid = $uuid;
            $control->save();

            return $control;
        });

        $this->announce($control, $before);

        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return $this->done($request, $visit, 'Fiche enregistrée.');
    }

    /** Inventaire : les quantités comptées corrigent le stock ; réassort demandé si le commercial le veut. */
    public function inventory(Request $request, ControlVisit $visit): RedirectResponse
    {
        $this->own($request, $visit);
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'counted_at' => ['nullable', 'date'],
            'restock' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.id' => ['required', 'integer', 'distinct'],
            'lines.*.counted' => ['required', 'integer', 'min:0', 'max:1000000'],
            'lines.*.sold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], ['lines.required' => 'Comptez au moins un produit.']);
        $uuid = strtolower($data['uuid']);

        // Déjà reçu : la réponse s'était perdue
        if ($visit->stockCounts()->where('uuid', $uuid)->exists()) {
            return $this->done($request, $visit);
        }

        [$at, $late] = OfflineTime::resolve($data['counted_at'] ?? null, 'counted_at');
        $lines = collect($data['lines'])->keyBy('id')->map(fn (array $l) => ['counted' => (int) $l['counted'], 'sold' => (int) ($l['sold'] ?? 0)]);
        $ids = SiteProduct::where('company_id', $visit->company_id)->where('site_id', $visit->site_id)->whereIn('id', $lines->keys())->whereHas('product')->pluck('id');
        abort_if($ids->isEmpty(), 422, 'Ces produits ne sont plus suivis dans ce point de vente.');

        $user = $request->user();
        $count = CommercialCount::record($visit, $user, $uuid, $at, $late, $lines->only($ids->all())->all());
        if (! $count) {
            return $this->done($request, $visit);
        }

        $count->load(['lines', 'site:id,name', 'counter:id,name']);
        if ($count->lines->contains(fn (StockCountLine $l) => $l->isAlarming())) {
            Notify::send(Notify::siteManagers($visit->company_id, [$visit->site_id]), LiveNotification::stockCountAlert($count));
        }

        $order = ($data['restock'] ?? false) ? PurchaseOrders::requestNow($user->company, $visit->site()->firstOrFail(), $user) : null;

        return $this->done($request, $visit, $order ? "Inventaire enregistré, bon de commande {$order->number} envoyé." : 'Inventaire enregistré.');
    }

    public function checkout(Request $request, ControlVisit $visit): RedirectResponse
    {
        $this->own($request, $visit);
        $data = $request->validate(['checked_out_at' => ['nullable', 'date']]);

        if ($visit->checked_out_at === null) {
            [$at] = OfflineTime::resolve($data['checked_out_at'] ?? null, 'checked_out_at', $visit->checked_in_at);
            $visit->update(['checked_out_at' => $at, 'status' => 'completed']);
        }

        return $this->done($request, $visit, 'Visite terminée.');
    }

    /** L'hôtesse apprend sa note ; ses responsables, une absence ou une note basse. Rien si la fiche refaite dit la même chose. */
    private function announce(HostessControl $control, ?HostessControl $before): void
    {
        if ($before && $before->presence === $control->presence && $before->rating === $control->rating) {
            return;
        }

        $control->load(['hostess', 'site:id,name', 'controller:id,name']);
        Notify::send($control->hostess, LiveNotification::hostessControlled($control));

        if ($control->isAlarming()) {
            Notify::send(Notify::siteManagers($control->company_id, [$control->site_id]), LiveNotification::controlAlert($control));
        }
    }

    /** Sa propre visite, récente : une fiche ne s'écrit pas des jours plus tard. */
    private function own(Request $request, ControlVisit $visit): void
    {
        abort_unless($visit->user_id === $request->user()->id, 404);
        abort_if($visit->checked_in_at->lt(now()->subHours(OfflineTime::MAX_AGE_HOURS)), 422, 'Cette visite est trop ancienne pour être modifiée.');
    }

    private function worksHere(int $hostessId, ControlVisit $visit): bool
    {
        $day = $visit->checked_in_at->toDateString();

        return User::whereKey($hostessId)->where('company_id', $visit->company_id)->where('role', Role::FieldAgent)->exists()
            && Affectation::where('user_id', $hostessId)->where('site_id', $visit->site_id)->where('status', 'active')
                ->whereDate('starts_on', '<=', $day)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))->exists();
    }

    private function done(Request $request, ControlVisit $visit, ?string $message = null): RedirectResponse
    {
        HandleBackgroundSync::done($request, ['visit' => $visit->uuid]);
        $response = redirect()->route('commercial.home');

        return $message ? $response->with('success', $message) : $response;
    }
}
