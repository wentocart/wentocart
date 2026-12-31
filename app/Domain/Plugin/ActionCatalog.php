<?php

namespace App\Domain\Plugin;

/**
 * Published before/after actions. Apps listen with hook.listen and the
 * matching action.* hooks in app.json. They cannot abort core writes.
 */
final class ActionCatalog
{
    public const NAMES = [
        'catalog.product.save',
        'catalog.product.delete',
        'catalog.product.imported',
        'catalog.category.save',
        'catalog.brand.save',
        'catalog.supplier.save',
        'customer.save',
        'customer.delete',
        'customer.login',
        'customer.register',
        'customer.email.verified',
        'customer.address.save',
        'cart.add',
        'cart.update',
        'cart.delete',
        'order.create',
        'order.save',
        'order.status',
        'order.cancel',
        'order.refund',
        'order.delete',
        'order.restore',
        'checkout.place',
        'quote.request',
        'review.submit',
        'review.status',
        'newsletter.subscribe',
        'newsletter.unsubscribe',
        'discount.apply',
        'mail.send',
        'seller.save',
        'seller.status',
        'seller.product.save',
        'seller.product.status',
        'seller.order.split',
        'seller.order.status',
        'seller.payout',
        'seller.transaction',
        'seller.return',
    ];

    /** @var list<string> Keys stripped from payloads before dispatching to extensions */
    public const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'token',
        'reset_token',
        'access_token',
        'secret',
        'api_key',
        'otp',
        'session_id',
        'remember_token',
    ];

    /** @return list<string> */
    public static function hooks(): array
    {
        $out = [];
        foreach (self::NAMES as $name) {
            $out[] = 'action.'.$name.'.before';
            $out[] = 'action.'.$name.'.after';
        }

        return $out;
    }

    public static function allows(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }
}
