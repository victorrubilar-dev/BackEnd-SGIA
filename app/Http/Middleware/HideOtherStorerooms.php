<?php

namespace App\Http\Middleware;

use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\Estante;
use App\Models\Location;
use App\Models\Product;
use App\Models\Zona;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un pañolero no alcanza el inventario de otro pañol (`Location::scopeVisibleTo`): si la ruta trae un producto,
 * ubicación, cajón, unidad, estante o zona que no ve, responde 404 como si no existiera.
 */
class HideOtherStorerooms
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->loanStoreroomId() !== null) {
            foreach ($request->route()?->parameters() ?? [] as $model) {
                $scoped = $model instanceof Product || $model instanceof Location || $model instanceof Cajon
                    || $model instanceof EquipmentUnit || $model instanceof Estante || $model instanceof Zona;

                if ($scoped && ! $model->newQuery()->whereKey($model->getKey())->visibleTo($user)->exists()) {
                    abort(404, 'No encontrado.');
                }
            }
        }

        return $next($request);
    }
}
