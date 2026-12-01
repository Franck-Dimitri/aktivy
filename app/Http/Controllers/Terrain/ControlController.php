<?php

namespace App\Http\Controllers\Terrain;

use App\Http\Controllers\Controller;
use App\Models\HostessControl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** « Mes contrôles » : l'hôtesse voit ses notes. Ni le commentaire, ni la photo. */
class ControlController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $mine = fn () => HostessControl::where('hostess_id', $request->user()->id);
        $average = $mine()->avg('rating');

        return Inertia::render('terrain/controles', [
            'average' => $average !== null ? round((float) $average, 1) : null,
            'controls' => $mine()->with(['visit:id,checked_in_at', 'site:id,name', 'controller:id,name'])
                ->latest('id')->paginate(20)
                ->through(fn (HostessControl $c) => [
                    'uuid' => $c->uuid,
                    'date' => $c->visit->checked_in_at->format('d/m/Y'),
                    'site' => $c->site?->name,
                    'commercial' => $c->controller?->name,
                    'presence' => $c->presence,
                    'rating' => $c->rating,
                ]),
        ]);
    }
}
