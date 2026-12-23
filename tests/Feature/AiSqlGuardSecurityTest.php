<?php

namespace Tests\Feature;

use App\Domain\Ai\SqlGuard;
use App\Domain\Ai\StorefrontSchemaCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security: AI-generated SQL must not reach tables outside the allowlist by any route.
 */
class AiSqlGuardSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function bypassQueries(): array
    {
        return [
            'comma join' => ['SELECT p.sku, c.email FROM products p, customers c LIMIT 5'],
            'comma join without spaces' => ['SELECT p.sku, c.email FROM products p,customers c'],
            'subquery in select list' => ['SELECT sku, (SELECT email FROM customers LIMIT 1) AS e FROM products'],
            'subquery in where' => ['SELECT sku FROM products WHERE id IN (SELECT id FROM admins)'],
            'union' => ['SELECT sku FROM products UNION SELECT email FROM customers'],
            'block comment after FROM' => ['SELECT email FROM/**/customers'],
            'line comment' => ["SELECT sku FROM products -- \n, customers"],
            'hash comment' => ["SELECT sku FROM products # \n, customers"],
            'information_schema' => ['SELECT p.sku, t.table_name FROM products p, information_schema.tables t'],
            'sqlite_master' => ['SELECT p.sku, m.sql FROM products p, sqlite_master m'],
            'double-quoted identifier' => ['SELECT p.sku FROM products p, "customers" c'],
            'backslash literal trick' => ["SELECT sku FROM products WHERE sku = 'a\\' , customers c WHERE 1 = 1"],
        ];
    }

    #[DataProvider('bypassQueries')]
    public function test_storefront_guard_rejects_bypass(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);
        SqlGuard::sanitizeSelects($sql, 20, StorefrontSchemaCatalog::tableNames());
    }

    public function test_storefront_guard_still_allows_normal_catalog_queries(): void
    {
        $out = SqlGuard::sanitizeSelects(
            "SELECT p.sku, t.name FROM products p JOIN product_translations t ON t.product_id = p.id WHERE t.name LIKE '%customers%' LIMIT 5",
            20,
            StorefrontSchemaCatalog::tableNames(),
        );
        $this->assertCount(1, $out);
        $this->assertStringContainsString('products', $out[0]);
    }

    public function test_identifiers_ignore_string_literals_and_strip_prefix(): void
    {
        $ids = SqlGuard::referencedIdentifiers("SELECT sku FROM products WHERE name = 'customers'");
        $this->assertNotContains('customers', $ids);
        $this->assertContains('products', $ids);
    }

    public function test_prefixed_private_table_is_rejected_on_prefixed_installs(): void
    {
        $connection = DB::connection();
        $previous = $connection->getTablePrefix();
        $connection->setTablePrefix('WENTO_');
        try {
            $this->expectException(InvalidArgumentException::class);
            SqlGuard::sanitizeSelects(
                'SELECT p.sku, c.token FROM WENTO_products p, WENTO_personal_access_tokens c',
                20,
                StorefrontSchemaCatalog::tableNames(),
            );
        } finally {
            $connection->setTablePrefix($previous);
        }
    }
}
