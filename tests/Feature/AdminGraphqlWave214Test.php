<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGraphqlWave214Test extends TestCase
{
    use RefreshDatabase;

    public function test_api_landing_lists_surfaces_and_leads(): void
    {
        $this->seed();

        $html = $this->get('/api');
        $html->assertOk();
        $this->assertStringContainsString('API', $html->getContent());
        $this->assertStringContainsString('llms.txt', $html->getContent());
        $this->assertStringContainsString('Integration', $html->getContent());

        $json = $this->getJson('/api/json');
        $json->assertOk();
        $this->assertSame('v1', (string) $json->json('version'));
        $this->assertNotEmpty($json->json('surfaces.store.graphql'));
        $this->assertNotEmpty($json->json('surfaces.console.integrations'));
        $this->assertNotEmpty($json->json('docs.llms'));
        $highlights = $json->json('highlights') ?? [];
        $this->assertIsArray($highlights);
        $this->assertGreaterThanOrEqual(3, count($highlights));

        $v1 = $this->getJson('/api/v1?json=1');
        $v1->assertOk();
        $this->assertSame((string) $json->json('surfaces.console.rest_base'), (string) $v1->json('surfaces.console.rest_base'));
    }
}
