<?php

namespace Tests\Feature;

use App\Support\Modules;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** NUOVO — ogni rotta API appartiene a un servizio delle licenze o alla base (regola per le funzioni future). */
class ModulesTest extends TestCase
{
    public function test_ogni_rotta_ha_un_servizio(): void
    {
        $orphans = [];
        foreach (Route::getRoutes() as $r) {
            $uri = $r->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }
            if (Modules::forApiPath($uri) === false) {
                $orphans[] = $uri;
            }
        }
        $this->assertSame([], array_values(array_unique($orphans)), 'Rotte senza servizio: aggiungile in App\\Support\\Modules (e in resources/frontend/lib/modules.ts per le pagine).');
    }

    public function test_dipendenze(): void
    {
        $this->assertSame(['food_cost', 'profitability'], Modules::normalize(['profitability']));
        $this->assertSame(['orders', 'sales'], Modules::normalize(['sales', 'inesistente']));
    }
}
