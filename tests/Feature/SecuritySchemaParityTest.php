<?php

namespace Tests\Feature;

use App\Domain\Platform\Upgrade\UpgradePatchRegistry;
use Database\Upgrades\V1_1_0_SecurityHardeningSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fresh installs load database/schema/*.sql and upgrades run database/upgrades
 * patches; release ZIPs do not ship database/migrations. Every column the
 * security fixes rely on must therefore be in both dumps and in an upgrade patch.
 */
class SecuritySchemaParityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function schema_dumps_carry_the_security_columns(): void
    {
        $mysql = (string) file_get_contents(database_path('schema/mysql-schema.sql'));
        $sqlite = (string) file_get_contents(database_path('schema/sqlite-schema.sql'));

        // Encrypted TOTP seeds are ~200 characters: varchar(64) would truncate or reject them.
        $this->assertStringNotContainsString('`totp_secret` varchar(64)', $mysql);
        $this->assertSame(2, substr_count($mysql, '`totp_secret` text DEFAULT NULL'));
        $this->assertSame(2, substr_count($mysql, '`totp_last_step` bigint(20) unsigned DEFAULT NULL'));
        $this->assertStringContainsString('`author_admin_id` bigint(20) unsigned DEFAULT NULL', $mysql);

        $this->assertSame(2, substr_count($sqlite, '"totp_last_step" integer'));
        $this->assertStringContainsString('"author_admin_id" integer', $sqlite);
    }

    #[Test]
    public function upgrade_patch_is_registered_for_1_1_0(): void
    {
        $classes = array_map(fn ($p) => get_class($p), UpgradePatchRegistry::pending('1.0.0', '1.1.0'));

        $this->assertContains(V1_1_0_SecurityHardeningSchema::class, $classes);
    }

    #[Test]
    public function upgrade_patch_adds_missing_columns_and_encrypts_plain_totp_seeds_once(): void
    {
        // Simulate a 1.0.x shop: no new columns, plaintext seed.
        Schema::table('admins', fn (Blueprint $t) => $t->dropColumn('totp_last_step'));
        Schema::table('automations', function (Blueprint $t): void {
            $t->dropIndex('automations_author_admin_id_index');
            $t->dropColumn('author_admin_id');
        });
        $id = DB::table('admins')->insertGetId([
            'name' => 'Old shop admin',
            'email' => 'old-admin@example.com',
            'password' => bcrypt('x'),
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ]);

        (new V1_1_0_SecurityHardeningSchema)->up();

        $this->assertTrue(Schema::hasColumn('admins', 'totp_last_step'));
        $this->assertTrue(Schema::hasColumn('customers', 'totp_last_step'));
        $this->assertTrue(Schema::hasColumn('automations', 'author_admin_id'));

        $stored = (string) DB::table('admins')->where('id', $id)->value('totp_secret');
        $this->assertNotSame('JBSWY3DPEHPK3PXP', $stored);
        $this->assertSame('JBSWY3DPEHPK3PXP', Crypt::decryptString($stored));

        // Running it again changes nothing.
        (new V1_1_0_SecurityHardeningSchema)->up();
        $this->assertSame($stored, (string) DB::table('admins')->where('id', $id)->value('totp_secret'));
    }
}
