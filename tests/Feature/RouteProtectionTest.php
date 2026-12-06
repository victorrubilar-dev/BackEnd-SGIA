<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteProtectionTest extends TestCase
{
    /** Rutas públicas a propósito: el login y el chequeo de salud (solo estados). */
    private const PUBLIC = ['api/login', 'api/health'];

    public function test_every_api_route_except_login_rejects_guests(): void
    {
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || in_array($route->uri(), self::PUBLIC, true)) {
                continue;
            }

            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, $uri)->assertUnauthorized("{$method} {$uri}");
                $checked++;
            }
        }

        $this->assertGreaterThan(50, $checked);
    }

    /**
     * Toda ruta nueva debe declarar `role:` o estar aquí a propósito
     * (accesible a cualquier autenticado; el recurso se protege con Policy).
     */
    public function test_every_api_route_declares_roles_or_is_explicitly_shared(): void
    {
        $shared = [
            'api/me', 'api/password', 'api/logout', 'api/devices', 'api/devices/{id}',
            'api/logout-all', 'api/tokens', 'api/tokens/{tokenId}', 'api/tokens/revoke-others',
            'api/locations', 'api/locations/{location}', 'api/cajones', 'api/cajones/{cajon}',
            // REQ-22: lectura del plano de la sala para todo usuario autenticado; la escritura exige DIR-01/PAN-01.
            'api/locations/{location}/map', 'api/estantes', 'api/estantes/{estante}', 'api/estantes/{estante}/contents', 'api/zonas', 'api/zonas/{zona}',
            'api/settings', 'api/storerooms', 'api/storerooms/{storeroom}',
            'api/equipment/{product}/technical-sheet', 'api/equipment/{product}/reports',
            'api/incident-reports', 'api/incident-reports/{incidentReport}', 'api/incident-reports/{incidentReport}/pdf', 'api/incident-reports/{incidentReport}/signature', 'api/incident-reports/{incidentReport}/status', 'api/incident-reports/{incidentReport}/attachment',
            'api/products', 'api/products/{product}', 'api/products/{product}/location',
            'api/products/{product}/barcode', 'api/products/{product}/status', 'api/products/{product}/condition',
            'api/products/{product}/units', 'api/products/{product}/photo', 'api/equipment-units', 'api/equipment-units/by-code/{code}',
            'api/equipment-units/{equipmentUnit}', 'api/equipment-units/{equipmentUnit}/barcode', 'api/equipment-units/{equipmentUnit}/technical-sheet', 'api/equipment-units/{equipmentUnit}/maintenance-sheet', 'api/equipment-units/{equipmentUnit}/reports', 'api/incident-reports/{incidentReport}/evidence-photo',
        ];

        $unprotected = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/') || in_array($uri, self::PUBLIC, true) || in_array($uri, $shared, true)) {
                continue;
            }

            $hasRole = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'role:'));

            if (! $hasRole) {
                $unprotected[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame([], $unprotected, 'Rutas sin middleware role: ni en la lista de compartidas.');
    }
}
