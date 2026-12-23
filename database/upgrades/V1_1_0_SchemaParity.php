<?php

namespace Database\Upgrades;

use App\Domain\Platform\Upgrade\UpgradePatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bring shops installed from pre-Dec-10 schema dumps up to parity with
 * 2026_12_10 migrations (RTL languages, B2B group prices & PO numbers,
 * marketplace KYC/threads/tax rules, OAuth2, CMS blocks, and POS outlets).
 */
final class V1_1_0_SchemaParity implements UpgradePatch
{
    public function version(): string
    {
        return '1.1.0';
    }

    public function description(): string
    {
        return 'Add missing 1.1.0 columns and tables (PO numbers, B2B group prices, RTL flag, KYC/threads/tax, OAuth2, POS, CMS blocks).';
    }

    public function up(): void
    {
        if (Schema::hasTable('languages') && ! Schema::hasColumn('languages', 'is_rtl')) {
            Schema::table('languages', function (Blueprint $table): void {
                $table->boolean('is_rtl')->default(false)->after('is_default');
            });

            DB::table('languages')
                ->whereIn('code', ['ar', 'he', 'fa', 'ur', 'ps', 'dv', 'yi'])
                ->update(['is_rtl' => true]);
        }

        if (! Schema::hasTable('product_group_prices')) {
            Schema::create('product_group_prices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();
                $table->decimal('min_qty', 10, 3)->default(1);
                $table->decimal('price', 12, 2);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['product_id', 'customer_group_id', 'is_active'], 'pgp_lookup_idx');
            });
        }

        if (Schema::hasTable('sellers')) {
            Schema::table('sellers', function (Blueprint $table): void {
                if (! Schema::hasColumn('sellers', 'kyc_status')) {
                    $table->string('kyc_status', 24)->default('unverified')->after('status');
                }
                if (! Schema::hasColumn('sellers', 'kyc_verified_at')) {
                    $table->timestamp('kyc_verified_at')->nullable()->after('kyc_status');
                }
                if (! Schema::hasColumn('sellers', 'stripe_connect_account_id')) {
                    $table->string('stripe_connect_account_id', 120)->nullable()->after('kyc_verified_at');
                }
                if (! Schema::hasColumn('sellers', 'paypal_merchant_id')) {
                    $table->string('paypal_merchant_id', 120)->nullable()->after('stripe_connect_account_id');
                }
                if (! Schema::hasColumn('sellers', 'razorpay_account_id')) {
                    $table->string('razorpay_account_id', 120)->nullable()->after('paypal_merchant_id');
                }
                if (! Schema::hasColumn('sellers', 'vat_number')) {
                    $table->string('vat_number', 64)->nullable()->after('tax_id');
                }
            });
        }

        if (Schema::hasTable('seller_withdrawals')) {
            Schema::table('seller_withdrawals', function (Blueprint $table): void {
                if (! Schema::hasColumn('seller_withdrawals', 'gateway_driver')) {
                    $table->string('gateway_driver', 40)->nullable()->after('payout_rail');
                }
                if (! Schema::hasColumn('seller_withdrawals', 'gateway_reference')) {
                    $table->string('gateway_reference', 120)->nullable()->after('gateway_driver');
                }
                if (! Schema::hasColumn('seller_withdrawals', 'gateway_status')) {
                    $table->string('gateway_status', 40)->nullable()->after('gateway_reference');
                }
                if (! Schema::hasColumn('seller_withdrawals', 'gateway_payload')) {
                    $table->json('gateway_payload')->nullable()->after('gateway_status');
                }
            });
        }

        if (! Schema::hasTable('seller_kyc_documents')) {
            Schema::create('seller_kyc_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('seller_id')->constrained('sellers')->cascadeOnDelete();
                $table->string('document_type', 40);
                $table->string('document_number', 120)->nullable();
                $table->string('file_path', 255);
                $table->string('status', 24)->default('pending');
                $table->text('rejection_reason')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['seller_id', 'status']);
            });
        }

        if (! Schema::hasTable('seller_message_threads')) {
            Schema::create('seller_message_threads', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('seller_id')->constrained('sellers')->cascadeOnDelete();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->unsignedBigInteger('seller_order_id')->nullable();
                $table->string('subject', 200);
                $table->string('status', 24)->default('open');
                $table->text('dispute_reason')->nullable();
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();

                $table->index(['seller_id', 'status']);
                $table->index(['customer_id', 'status']);
            });
        }

        if (! Schema::hasTable('seller_thread_messages')) {
            Schema::create('seller_thread_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('thread_id')->constrained('seller_message_threads')->cascadeOnDelete();
                $table->string('sender_type', 24);
                $table->unsignedBigInteger('sender_id')->nullable();
                $table->text('body');
                $table->json('attachments')->nullable();
                $table->boolean('is_read')->default(false);
                $table->timestamps();

                $table->index(['thread_id', 'is_read']);
            });
        }

        if (! Schema::hasTable('seller_tax_rules')) {
            Schema::create('seller_tax_rules', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('seller_id')->constrained('sellers')->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('country_code', 2);
                $table->string('region_code', 16)->nullable();
                $table->decimal('rate', 8, 4);
                $table->unsignedBigInteger('tax_class_id')->nullable();
                $table->string('vat_registration', 64)->nullable();
                $table->boolean('is_compound')->default(false);
                $table->boolean('is_enabled')->default(true);
                $table->integer('priority')->default(0);
                $table->timestamps();

                $table->index(['seller_id', 'country_code', 'is_enabled'], 'seller_tax_lookup_idx');
            });
        }

        if (! Schema::hasTable('oauth2_clients')) {
            Schema::create('oauth2_clients', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('client_id', 80)->unique();
                $table->string('client_secret_hash', 255);
                $table->json('redirect_uris')->nullable();
                $table->json('scopes')->nullable();
                $table->boolean('is_confidential')->default(true);
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('oauth2_refresh_tokens')) {
            Schema::create('oauth2_refresh_tokens', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('oauth2_client_id')->constrained('oauth2_clients')->cascadeOnDelete();
                $table->string('subject_type', 24)->default('client');
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('token_hash', 64)->unique();
                $table->json('scopes')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_outlets')) {
            Schema::create('pos_outlets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->nullable();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->string('name', 120);
                $table->string('code', 40)->unique();
                $table->string('address', 255)->nullable();
                $table->string('city', 100)->nullable();
                $table->string('country_code', 2)->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('email', 120)->nullable();
                $table->decimal('default_tax_rate', 8, 4)->default(0);
                $table->text('receipt_header')->nullable();
                $table->text('receipt_footer')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['store_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('pos_sessions')) {
            Schema::create('pos_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->nullable();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('register_name', 80)->default('Main Register');
                $table->decimal('opening_cash', 12, 2)->default(0);
                $table->decimal('closing_cash', 12, 2)->nullable();
                $table->decimal('expected_cash', 12, 2)->nullable();
                $table->decimal('cash_sales', 12, 2)->default(0);
                $table->decimal('card_sales', 12, 2)->default(0);
                $table->decimal('other_sales', 12, 2)->default(0);
                $table->decimal('variance', 12, 2)->nullable();
                $table->string('status', 20)->default('open');
                $table->timestamp('opened_at');
                $table->timestamp('closed_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['store_id', 'status']);
            });
        } else {
            Schema::table('pos_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('pos_sessions', 'outlet_id')) {
                    $table->unsignedBigInteger('outlet_id')->nullable()->after('store_id');
                }
                if (! Schema::hasColumn('pos_sessions', 'cash_sales')) {
                    $table->decimal('cash_sales', 12, 2)->default(0)->after('expected_cash');
                }
                if (! Schema::hasColumn('pos_sessions', 'card_sales')) {
                    $table->decimal('card_sales', 12, 2)->default(0)->after('cash_sales');
                }
                if (! Schema::hasColumn('pos_sessions', 'other_sales')) {
                    $table->decimal('other_sales', 12, 2)->default(0)->after('card_sales');
                }
                if (! Schema::hasColumn('pos_sessions', 'variance')) {
                    $table->decimal('variance', 12, 2)->nullable()->after('other_sales');
                }
            });
        }

        if (! Schema::hasTable('pos_cash_movements')) {
            Schema::create('pos_cash_movements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('pos_session_id')->constrained('pos_sessions')->cascadeOnDelete();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('type', 20);
                $table->decimal('amount', 12, 2);
                $table->string('reason', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pos_held_orders')) {
            Schema::create('pos_held_orders', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('store_id')->nullable();
                $table->unsignedBigInteger('outlet_id')->nullable();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('reference', 80);
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->string('customer_name', 120)->nullable();
                $table->json('items');
                $table->decimal('discount_amount', 12, 2)->default(0);
                $table->string('note', 255)->nullable();
                $table->timestamps();

                $table->index(['store_id', 'outlet_id']);
            });
        }

        if (Schema::hasTable('cms_pages') && ! Schema::hasColumn('cms_pages', 'blocks')) {
            Schema::table('cms_pages', function (Blueprint $table): void {
                $table->json('blocks')->nullable();
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table): void {
                if (! Schema::hasColumn('orders', 'po_number')) {
                    $table->string('po_number', 80)->nullable()->after('customer_note');
                }
                if (! Schema::hasColumn('orders', 'pos_outlet_id')) {
                    $table->unsignedBigInteger('pos_outlet_id')->nullable()->after('store_id');
                }
                if (! Schema::hasColumn('orders', 'offline_uuid')) {
                    $table->string('offline_uuid', 64)->nullable()->unique()->after('pos_outlet_id');
                }
            });
        }
    }
}
