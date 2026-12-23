<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    public function test_storefront_shell_is_ok(): void
    {
        $this->seed();

        $this->get('/')->assertOk()->assertSee('WentoCart', false);
        // A bare slug 301s to the canonical {id}-{slug} URL.
        $canonical = $this->get('/demo-cotton-tee')->assertStatus(301)->headers->get('Location');
        $this->assertMatchesRegularExpression('#/\d+-demo-cotton-tee$#', (string) $canonical);
        $this->get($canonical)->assertOk()->assertSee('Demo Cotton Tee', false);
        $this->get('/api/v1/catalog/home')->assertOk()->assertJsonStructure(['featured', 'blocks', 'category_shelves']);
        $this->get('/api/v1/catalog/search?q=Demo')->assertOk();
    }
}
