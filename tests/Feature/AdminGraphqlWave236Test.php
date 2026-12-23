<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGraphqlWave236Test extends TestCase
{
    use RefreshDatabase;

    public function test_playground_auto_inject_and_graphql_path_aliases(): void
    {
        $this->seed();

        config([
            'wento.api_playground.auto_inject_storefront_key' => false,
            'wento.api_playground.storefront_key' => '',
        ]);

        $off = $this->get('/api/v1/store/playground');
        $off->assertOk();
        $offHtml = (string) $off->getContent();
        $this->assertStringContainsString('Auto-inject', $offHtml);
        $this->assertStringContainsString('OFF', $offHtml);
        $this->assertStringNotContainsString('data-storefront-key', $offHtml);

        config([
            'wento.api_playground.auto_inject_storefront_key' => true,
            'wento.api_playground.storefront_key' => 'pk_storefront_w236_test_key',
        ]);

        $on = $this->get('/api/v1/store/playground');
        $on->assertOk();
        $onHtml = (string) $on->getContent();
        $this->assertStringContainsString('Auto-inject', $onHtml);
        $this->assertStringContainsString('ON', $onHtml);
        $this->assertStringContainsString('data-storefront-key="pk_storefront_w236_test_key"', $onHtml);
        $this->assertStringContainsString('pk_storefront_w236_test_key', $onHtml);

        config(['app.debug' => true]);
        $gql = $this->get('/api/v1/graphiql');
        $gql->assertOk();
        $gqlHtml = (string) $gql->getContent();
        $this->assertStringContainsString('Auto-inject ON', $gqlHtml);
        $this->assertStringContainsString('pk_storefront_w236_test_key', $gqlHtml);
        $this->assertStringContainsString('X-STOREFRONT-KEY', $gqlHtml);

        // The foreign /api/graphql alias was removed; only the canonical /api/v1/graphql path is served.
        $this->postJson('/api/graphql', ['query' => '{ __typename }'])->assertNotFound();
        $shop = $this->postJson('/api/v1/graphql', [
            'query' => '{ __typename }',
        ]);
        $shop->assertOk();
        $this->assertSame('Query', (string) $shop->json('data.__typename'));

        $landing = $this->getJson('/api/json');
        $landing->assertOk();
        $this->assertStringEndsWith('/api/v1/graphql', (string) $landing->json('surfaces.store.graphql'));
        $this->assertStringEndsWith('/api/v1/graphiql', (string) $landing->json('surfaces.store.graphiql'));
    }
}
