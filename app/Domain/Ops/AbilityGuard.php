<?php

namespace App\Domain\Ops;

use App\Models\Admin;
use InvalidArgumentException;

/**
 * Security: decides whether an admin may run an ability with a given input. Used for
 * interactive runs (Operator, AI) and for automations, which run with their author's
 * rights.
 */
final class AbilityGuard
{
    /** Abilities that write arbitrary shop settings keys. */
    private const SETTINGS_ABILITIES = ['settings.put', 'settings.bulk'];

    /**
     * Security: rolling back a staff change rewrites the record directly, so it needs the
     * permission for that kind of record, not just Activity. Unknown kinds: super admin.
     */
    private const STAFF_ENTITY_PERMISSIONS = [
        'product' => 'catalog.products',
        'product_translation' => 'catalog.products',
        'category' => 'catalog.categories',
        'brand' => 'catalog.brands',
        'cms_page' => 'cms.pages',
        'customer' => 'customers.customers',
        'order' => 'orders.manage',
    ];

    /**
     * @param  array<string, mixed>  $input
     */
    public static function assertAdminMay(?Admin $admin, Ability $ability, array $input): void
    {
        if (! $admin instanceof Admin) {
            throw new InvalidArgumentException('An admin is required to run '.$ability->code().'.');
        }
        if (! $admin->hasPermission($ability->permission()) && ! $admin->hasPermission('*')) {
            throw new InvalidArgumentException('You do not have permission for '.$ability->code().'.');
        }
        if (! $admin->isSuperAdmin() && self::securitySettingKeys($ability, $input) !== []) {
            throw new InvalidArgumentException('Only a super admin can change security settings ('.implode(', ', self::securitySettingKeys($ability, $input)).').');
        }
    }

    /**
     * Security: undoing an operation writes the same records as running it, so it needs
     * the same rights: the ability's permission, super admin for security settings
     * (taken from the input and from every item being restored), and for staff changes
     * the permission for each kind of record restored.
     *
     * @param  iterable<\App\Domain\Ops\Models\OperationItem>  $items
     */
    public static function assertAdminMayRollback(?Admin $admin, Ability $ability, array $input, iterable $items): void
    {
        self::assertAdminMay($admin, $ability, $input);
        if ($admin->isSuperAdmin()) {
            return;
        }
        foreach ($items as $item) {
            if (! $item->reversible || $item->rolled_back) {
                continue;
            }
            if (in_array($ability->code(), self::SETTINGS_ABILITIES, true)) {
                $before = is_array($item->before_state) ? $item->before_state : [];
                foreach ([(string) ($before['key'] ?? ''), (string) $item->label] as $key) {
                    if ($key !== '' && self::isSecurityKey($key)) {
                        throw new InvalidArgumentException('Only a super admin can change security settings ('.$key.').');
                    }
                }
            }
            if ($ability->code() === StaffChangeJournal::ABILITY) {
                $permission = self::STAFF_ENTITY_PERMISSIONS[(string) $item->entity_type] ?? null;
                if ($permission === null || ! $admin->hasPermission($permission)) {
                    throw new InvalidArgumentException('You do not have permission to undo changes to '.str_replace('_', ' ', (string) $item->entity_type).' records.');
                }
            }
        }
    }

    /**
     * Setting keys in $input that control sign-in security or privacy.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function securitySettingKeys(Ability $ability, array $input): array
    {
        if (! in_array($ability->code(), self::SETTINGS_ABILITIES, true)) {
            return [];
        }
        $keys = $ability->code() === 'settings.put'
            ? [(string) ($input['key'] ?? '')]
            : array_map('strval', array_keys(is_array($input['values'] ?? null) ? $input['values'] : []));

        return array_values(array_filter(array_map('trim', $keys), static fn (string $key) => self::isSecurityKey($key)));
    }

    public static function isSecurityKey(string $key): bool
    {
        $key = strtolower(trim($key));

        return str_starts_with($key, 'privacy.')
            || str_starts_with($key, 'security.')
            || str_contains($key, 'mfa')
            || str_contains($key, 'totp');
    }
}
