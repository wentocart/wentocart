<?php

namespace Tests\Unit;

use App\Domain\Plugin\ExtensionCatalog;
use App\Domain\Plugin\HookCatalog;
use App\Support\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

class HookSecurityCatalogTest extends TestCase
{
    protected function tearDown(): void
    {
        HookManager::flush();
        parent::tearDown();
    }

    public function test_hook_manager_strips_sensitive_keys_and_clamps_negative_totals(): void
    {
        $seen = [];
        HookManager::listen('action.customer.login.after', function (array $payload) use (&$seen): void {
            $seen = $payload;
        });

        HookManager::fire('action.customer.login.after', [
            'customer_id' => 42,
            'email' => 'buyer@example.com',
            'password' => 'secret123',
            'reset_token' => 'tok-abc',
        ]);

        $this->assertSame(42, $seen['customer_id'] ?? null);
        $this->assertArrayNotHasKey('password', $seen);
        $this->assertArrayNotHasKey('reset_token', $seen);

        HookManager::listen(HookCatalog::FILTER_CHECKOUT_TOTALS, function (array $payload): array {
            $payload['total'] = -50;
            $payload['currency'] = 'XXX';

            return $payload;
        });

        $filtered = HookManager::fire(HookCatalog::FILTER_CHECKOUT_TOTALS, [
            'total' => 99.50,
            'currency' => 'USD',
        ]);

        $this->assertSame(99.50, $filtered['total']);
        $this->assertSame('USD', $filtered['currency']);
    }

    public function test_restricted_form_slots_require_structured_descriptors(): void
    {
        $this->assertTrue(ExtensionCatalog::isStructuredOnlySlot('storefront.login.form.field'));
        $this->assertTrue(ExtensionCatalog::isStructuredOnlySlot('storefront.signup.form.field'));
        $this->assertFalse(ExtensionCatalog::isStructuredOnlySlot('storefront.footer'));
    }
}
