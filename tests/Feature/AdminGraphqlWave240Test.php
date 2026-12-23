<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGraphqlWave240Test extends TestCase
{
    use RefreshDatabase;

    public function test_openapi_merges_live_laravel_routes(): void
    {
        $this->seed();

        $shop = $this->getJson('/api/v1/store/docs');
        $shop->assertOk();
        $shopPaths = $shop->json('paths') ?? [];
        $this->assertIsArray($shopPaths);
        $this->assertGreaterThanOrEqual(40, count($shopPaths), 'shop OpenAPI should discover many /store routes');
        $this->assertNotEmpty($shop->json('paths./store/customer/login.post'));
        $this->assertGreaterThanOrEqual(40, (int) $shop->json('x-wento-path-count'));
        // A route that may not be in the hand-curated list but exists in api.php
        $this->assertTrue(
            isset($shopPaths['/store/eu-withdrawal-status'])
            || isset($shopPaths['/store/newsletters'])
            || isset($shopPaths['/store/contact-us']),
            'discovered shop routes should include non-curated endpoints'
        );

        $admin = $this->getJson('/api/v1/console/docs');
        $admin->assertOk();
        $adminPaths = $admin->json('paths') ?? [];
        $this->assertIsArray($adminPaths);
        $this->assertGreaterThanOrEqual(80, count($adminPaths), 'admin OpenAPI should discover many /console routes');
        $this->assertNotEmpty($admin->json('paths./console/dashboard/stats.get'));
        $this->assertGreaterThanOrEqual(80, (int) $admin->json('x-wento-path-count'));
        $this->assertTrue(
            isset($adminPaths['/console/marketing/campaigns'])
            || isset($adminPaths['/console/rma/requests'])
            || isset($adminPaths['/console/settings/integrations']),
            'discovered admin routes should include marketing/RMA/integrations'
        );

        // Non-curated routes are merged in from the live route table, with clean paths.
        $this->assertTrue((bool) $shop->json('paths./store/eu-withdrawal-status.get.x-wento-discovered'));
        foreach (array_merge(array_keys($shopPaths), array_keys($adminPaths)) as $path) {
            $this->assertStringStartsNotWith('//', (string) $path);
        }
    }
}
