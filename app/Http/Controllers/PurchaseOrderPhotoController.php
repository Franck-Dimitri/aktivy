<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Affectation;
use App\Models\PurchaseOrderPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Photo d'un bon papier : l'hôtesse qui l'a envoyée ou affectée au site, et les responsables du site.
 */
class PurchaseOrderPhotoController extends Controller
{
    public function __invoke(Request $request, PurchaseOrderPhoto $photo): StreamedResponse
    {
        $user = $request->user();
        $order = $photo->order;

        $allowed = $order->company_id === $user->company_id && match ($user->role) {
            Role::CompanyAdmin, Role::Supervisor => $user->managesSite($order->site_id),
            Role::FieldAgent => $photo->user_id === $user->id || Affectation::current()->where('user_id', $user->id)->where('site_id', $order->site_id)->exists(),
            default => false,
        };

        abort_unless($allowed, 403);
        abort_unless(Storage::disk('local')->exists($photo->path), 404);

        return Storage::disk('local')->response($photo->path, headers: ['Cache-Control' => 'private, max-age=86400']);
    }
}
