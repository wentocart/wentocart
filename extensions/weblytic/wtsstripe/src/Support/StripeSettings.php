<?php

namespace Modules\Weblytic\Wtsstripe\Support;

final class StripeValidationException extends \RuntimeException
{
    /** @param  array<string, string>  $errors */
    public function __construct(public array $errors)
    {
        parent::__construct('Stripe settings validation failed.');
    }
}

class StripeSettings
{
    public const MODE_SANDBOX = 'sandbox';

    public const MODE_PRODUCTION = 'production';

    public const FORM_REDIRECT = 'redirect';

    public const FORM_PAYMENT = 'payment';

    public const FORM_CARD = 'card';

    public const ACTION_CAPTURE = 'capture';

    public const ACTION_AUTHORIZE = 'authorize';

    /** Events the "Set up webhook automatically" button subscribes to, and that the handler understands. */
    public const WEBHOOK_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.amount_capturable_updated',
        'payment_intent.canceled',
        'charge.succeeded',
        'charge.failed',
        'charge.captured',
        'charge.updated',
        'charge.refunded',
        'charge.refund.updated',
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
        'payment_method.detached',
    ];

    public const DEFAULT_SUCCESS_PATH = '/order/{number}';

    public const DEFAULT_CANCEL_PATH = '/checkout';

    /** @var list<string> */
    public const ORDER_STATUSES = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];

    public static function isPublishableKey(string $key): bool
    {
        return str_starts_with($key, 'pk_test_') || str_starts_with($key, 'pk_live_');
    }

    public static function isSecretKey(string $key): bool
    {
        return str_starts_with($key, 'sk_test_') || str_starts_with($key, 'sk_live_');
    }

    public static function isWebhookSecret(string $key): bool
    {
        return str_starts_with($key, 'whsec_');
    }

    public static function normalizeMode(string $mode): string
    {
        return $mode === self::MODE_PRODUCTION ? self::MODE_PRODUCTION : self::MODE_SANDBOX;
    }

    public static function normalizeFormType(string $type): string
    {
        return in_array($type, [self::FORM_REDIRECT, self::FORM_PAYMENT, self::FORM_CARD], true)
            ? $type
            : self::FORM_REDIRECT;
    }

    public static function normalizePaymentAction(string $action): string
    {
        return $action === self::ACTION_AUTHORIZE ? self::ACTION_AUTHORIZE : self::ACTION_CAPTURE;
    }

    /**
     * Statement descriptor suffix for card payments: Latin letters, digits, spaces and a few symbols, at most 22
     * characters, never only digits. Stripe rejects < > \ ' " * and the whole request with them, so they are dropped.
     */
    public static function normalizeDescriptorSuffix(string $suffix): string
    {
        $suffix = preg_replace('/[^A-Za-z0-9 .,\-&#\/]/', '', $suffix) ?? '';
        $suffix = trim(preg_replace('/\s+/', ' ', $suffix) ?? '');
        $suffix = substr($suffix, 0, 22);
        if ($suffix !== '' && ctype_digit(str_replace(' ', '', $suffix))) {
            return '';
        }

        return trim($suffix);
    }

    /** A Stripe secret key's mode, so cached Stripe customers from test mode are never used live. */
    public static function keyMode(string $secretKey): string
    {
        return str_starts_with($secretKey, 'sk_live_') ? self::MODE_PRODUCTION : self::MODE_SANDBOX;
    }

    public static function normalizeFormLayout(string $layout): string
    {
        return in_array($layout, ['accordion', 'radio', 'tabs'], true) ? $layout : 'tabs';
    }

    public static function normalizeFormTheme(string $theme): string
    {
        return in_array($theme, ['stripe', 'flat', 'night'], true) ? $theme : 'stripe';
    }

    public static function normalizeOrderStatus(string $status, string $default = 'processing'): string
    {
        $status = strtolower(trim($status));

        return in_array($status, self::ORDER_STATUSES, true) ? $status : $default;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function orderStatusOptions(): array
    {
        return [
            ['value' => 'pending', 'label' => 'Pending'],
            ['value' => 'processing', 'label' => 'Processing'],
            ['value' => 'shipped', 'label' => 'Shipped'],
            ['value' => 'completed', 'label' => 'Completed'],
            ['value' => 'cancelled', 'label' => 'Cancelled'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function inferMode(array $values): string
    {
        $mode = trim((string) ($values['stripe_mode'] ?? ''));
        if ($mode !== '') {
            return self::normalizeMode($mode);
        }

        foreach (['live_secret_key', 'test_secret_key'] as $key) {
            $candidate = trim((string) ($values[$key] ?? ''));
            if (str_starts_with($candidate, 'sk_live_')) {
                return self::MODE_PRODUCTION;
            }
            if (str_starts_with($candidate, 'sk_test_')) {
                return self::MODE_SANDBOX;
            }
        }

        return self::MODE_SANDBOX;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function publishableKey(array $values): string
    {
        $mode = self::inferMode($values);

        return trim((string) ($mode === self::MODE_PRODUCTION
            ? ($values['live_publishable_key'] ?? '')
            : ($values['test_publishable_key'] ?? '')));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function secretKey(array $values): string
    {
        $mode = self::inferMode($values);

        return trim((string) ($mode === self::MODE_PRODUCTION
            ? ($values['live_secret_key'] ?? '')
            : ($values['test_secret_key'] ?? '')));
    }

    public static function amountInMinorUnits(float $amount, string $currency): int
    {
        return self::isZeroDecimal($currency) ? (int) round($amount) : (int) round($amount * 100);
    }

    /** Stripe's integer amount back in major units (1999 USD cents => 19.99). */
    public static function amountFromMinorUnits(int $minor, string $currency): float
    {
        return self::isZeroDecimal($currency) ? (float) $minor : round($minor / 100, 2);
    }

    public static function isZeroDecimal(string $currency): bool
    {
        return in_array(strtoupper($currency), [
            'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, bool>  $masked
     * @return array<string, mixed>
     */
    public static function validateAndNormalize(array $values, array $masked = []): array
    {
        $values['stripe_mode'] = self::normalizeMode(trim((string) ($values['stripe_mode'] ?? self::MODE_SANDBOX)));
        $values['form_type'] = self::normalizeFormType(trim((string) ($values['form_type'] ?? self::FORM_REDIRECT)));
        $values['form_layout'] = self::normalizeFormLayout(trim((string) ($values['form_layout'] ?? 'tabs')));
        $values['form_theme'] = self::normalizeFormTheme(trim((string) ($values['form_theme'] ?? 'stripe')));
        $values['spaced_accordion'] = filter_var($values['spaced_accordion'] ?? false, FILTER_VALIDATE_BOOL);
        $values['shop_name'] = LocalizedText::map($values['shop_name'] ?? null, '');
        $values['shop_description'] = LocalizedText::map($values['shop_description'] ?? null, '');
        $values['redirect_notice'] = LocalizedText::map($values['redirect_notice'] ?? null, '');
        $values['method_name'] = LocalizedText::map($values['method_name'] ?? null, '');
        $values['method_description'] = LocalizedText::map(
            $values['method_description'] ?? null,
            ''
        );
        $values['success_status'] = self::normalizeOrderStatus((string) ($values['success_status'] ?? 'processing'), 'processing');
        $values['fail_cancel_status'] = self::normalizeOrderStatus((string) ($values['fail_cancel_status'] ?? 'cancelled'), 'cancelled');
        $values['test_publishable_key'] = trim((string) ($values['test_publishable_key'] ?? ''));
        $values['test_secret_key'] = trim((string) ($values['test_secret_key'] ?? ''));
        $values['live_publishable_key'] = trim((string) ($values['live_publishable_key'] ?? ''));
        $values['live_secret_key'] = trim((string) ($values['live_secret_key'] ?? ''));
        $values['webhook_secret'] = trim((string) ($values['webhook_secret'] ?? ''));
        $values['payment_action'] = self::normalizePaymentAction(trim((string) ($values['payment_action'] ?? self::ACTION_CAPTURE)));
        $values['save_cards'] = filter_var($values['save_cards'] ?? true, FILTER_VALIDATE_BOOL);
        $values['show_saved_cards'] = filter_var($values['show_saved_cards'] ?? true, FILTER_VALIDATE_BOOL);
        $rawSuffix = trim((string) ($values['statement_descriptor_suffix'] ?? ''));
        $values['statement_descriptor_suffix'] = self::normalizeDescriptorSuffix($rawSuffix);

        $errors = [];
        $mode = $values['stripe_mode'];

        self::validateActiveKey($errors, $mode === self::MODE_SANDBOX, 'test_publishable_key', $values['test_publishable_key'], 'Stripe sandbox publishable key', true);
        self::validateActiveKey($errors, $mode === self::MODE_SANDBOX, 'test_secret_key', $values['test_secret_key'], 'Stripe sandbox secret key', false, $masked['test_secret_key'] ?? false);
        self::validateActiveKey($errors, $mode === self::MODE_PRODUCTION, 'live_publishable_key', $values['live_publishable_key'], 'Stripe live publishable key', true);
        self::validateActiveKey($errors, $mode === self::MODE_PRODUCTION, 'live_secret_key', $values['live_secret_key'], 'Stripe live secret key', false, $masked['live_secret_key'] ?? false);

        if ($values['webhook_secret'] !== '' && ! self::isWebhookSecret($values['webhook_secret'])) {
            $errors['values.webhook_secret'] = 'Webhook signing secrets start with whsec_.';
        }

        if ($rawSuffix !== '' && $values['statement_descriptor_suffix'] === '') {
            $errors['values.statement_descriptor_suffix'] = 'Use letters and digits (not only digits), up to 22 characters.';
        }

        $methodNameMap = $values['method_name'];
        $defaultCode = strtolower((string) \App\Domain\Localization\Models\Language::defaultCode());
        $defaultLabel = trim((string) ($methodNameMap[$defaultCode] ?? ''));
        if ($defaultLabel === '') {
            $defaultName = '';
            try {
                $defaultName = trim((string) \App\Domain\Localization\Models\Language::query()
                    ->where('is_default', true)
                    ->value('name'));
            } catch (\Throwable) {
                $defaultName = '';
            }
            if ($defaultName === '') {
                $defaultName = strtoupper($defaultCode);
            }
            $errors['values.method_name'] = 'Checkout label is required for the default language ('.$defaultName.').';
        }

        if ($errors !== []) {
            throw new StripeValidationException($errors);
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $errors
     */
    protected static function validateActiveKey(
        array &$errors,
        bool $active,
        string $field,
        string $value,
        string $label,
        bool $publishable,
        bool $stored = false,
    ): void {
        if (! $active) {
            return;
        }
        if ($value === '' && ! $stored) {
            $errors['values.'.$field] = $label.' is required.';

            return;
        }
        if ($value === '') {
            return;
        }
        if ($publishable && ! self::isPublishableKey($value)) {
            $errors['values.'.$field] = 'Invalid '.$label.'.';
        } elseif (! $publishable && ! self::isSecretKey($value)) {
            $errors['values.'.$field] = self::isPublishableKey($value)
                ? 'Use the secret key (sk_…), not the publishable key (pk_…).'
                : 'Invalid '.$label.'.';
        }
    }
}
