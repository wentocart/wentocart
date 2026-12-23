<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGraphqlWave233Test extends TestCase
{
    use RefreshDatabase;

    public function test_shop_openapi_docs_and_swagger_playground(): void
    {
        $this->seed();

        $docs = $this->getJson('/api/v1/store/docs');
        $docs->assertOk();
        $this->assertSame('3.0.3', (string) $docs->json('openapi'));
        $this->assertSame('WentoCart Shop API', (string) $docs->json('info.title'));
        $this->assertNotEmpty($docs->json('paths./store/customer/login.post'));
        $this->assertNotEmpty($docs->json('paths./store/checkout-orders.post'));
        $this->assertNotEmpty($docs->json('paths./store/customer-orders/{id}/cancel.post'));
        $this->assertArrayHasKey('customerBearer', $docs->json('components.securitySchemes') ?? []);
        $this->assertArrayHasKey('storefrontKey', $docs->json('components.securitySchemes') ?? []);
        $servers = $docs->json('servers') ?? [];
        $this->assertIsArray($servers);
        $this->assertNotEmpty($servers);
        $this->assertStringContainsString('/api/v1', (string) ($servers[0]['url'] ?? ''));

        $aliasDocs = $this->getJson('/api/v1/store/docs');
        $aliasDocs->assertOk();
        $this->assertSame((string) $docs->json('info.title'), (string) $aliasDocs->json('info.title'));

        $openapiAlias = $this->getJson('/api/v1/store/openapi.json');
        $openapiAlias->assertOk();
        $this->assertSame('3.0.3', (string) $openapiAlias->json('openapi'));

        $playground = $this->get('/api/v1/store/playground');
        $playground->assertOk();
        $html = (string) $playground->getContent();
        $this->assertStringContainsString('swagger-ui', $html);
        $this->assertStringContainsString('/api/v1/store/docs', $html);
        // Swagger UI comes from the shop's own build (no CDN); settings travel as data- attributes.
        $this->assertStringContainsString('id="swagger-ui"', $html);
        $this->assertStringContainsString('data-spec="http://localhost/api/v1/store/docs?format=json"', $html);
        $this->assertStringNotContainsString('unpkg.com', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // A browser opening the docs address gets the read-only reference page; tools keep the JSON.
        $reference = $this->get('/api/v1/store/docs', ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
        $reference->assertOk();
        $this->assertStringContainsString('text/html', (string) $reference->headers->get('Content-Type'));
        $this->assertStringContainsString('data-mode="reference"', (string) $reference->getContent());
        $this->assertStringContainsString('Download JSON', (string) $reference->getContent());
        $this->assertSame('3.0.3', (string) $this->get('/api/v1/store/docs', ['Accept' => '*/*'])->json('openapi'));
        $this->assertSame('3.0.3', (string) $this->get('/api/v1/store/docs?format=json', ['Accept' => 'text/html'])->json('openapi'));
        $this->assertSame('text/html; charset=UTF-8', (string) $playground->headers->get('Content-Type'));

        // The /api/shop playground alias was removed with the other foreign path aliases.

        $landing = $this->getJson('/api/json');
        $landing->assertOk();
        $this->assertStringContainsString('/store/docs', (string) $landing->json('docs.store_openapi'));
        $this->assertStringContainsString('/store/playground', (string) $landing->json('surfaces.store.playground'));
        $this->assertStringContainsString('/api/v1/store/docs', (string) $landing->json('surfaces.store.openapi'));
        $highlights = $landing->json('highlights') ?? [];
        $this->assertTrue(
            collect($highlights)->contains(fn ($h) => str_contains((string) $h, 'OpenAPI')),
            'landing should highlight Shop OpenAPI'
        );
    }
}
