<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginHttp;
use App\Domain\Plugin\Support\PluginSettings;

class PaypalSettings
{
    public const DRIVER = 'paypal';

    public const MODE_SANDBOX = 'sandbox';

    public const MODE_PRODUCTION = 'production';

    public const DEFAULT_SUCCESS_PATH = '/order/{number}';

    public const DEFAULT_CANCEL_PATH = '/checkout';

    public const DEFAULT_METHOD_NAME = 'PayPal';

    public const DEFAULT_METHOD_DESCRIPTION = 'Pay securely with PayPal.';

    public const DEFAULT_REDIRECT_NOTICE = 'You will be redirected to PayPal to complete your payment. Do not leave this page until your order has been completed on our website.';

    public const DEFAULT_BUTTONS_NOTICE = 'Click Place order, then finish paying with the PayPal buttons that appear here.';

    public const CHECKOUT_REDIRECT = 'redirect';

    public const CHECKOUT_BUTTONS = 'buttons';

    public const ACTION_CAPTURE = 'capture';

    public const ACTION_AUTHORIZE = 'authorize';

    /** @var list<string> */
    public const SECRET_KEYS = ['test_secret', 'live_secret'];

    /** @var list<string> */
    public const BUTTON_COLORS = ['gold', 'blue', 'silver', 'white', 'black'];

    /** @var list<string> */
    public const BUTTON_SHAPES = ['rect', 'pill', 'sharp'];

    /** @var list<string> */
    public const BUTTON_LABELS = ['paypal', 'checkout', 'buynow', 'pay'];

    /** @var list<string> */
    public const BUTTON_LAYOUTS = ['vertical', 'horizontal'];

    /**
     * Events the "Create webhook automatically" button subscribes to.
     *
     * @var list<string>
     */
    public const WEBHOOK_EVENTS = [
        'CHECKOUT.ORDER.APPROVED',
        'PAYMENT.CAPTURE.COMPLETED',
        'PAYMENT.CAPTURE.PENDING',
        'PAYMENT.CAPTURE.DENIED',
        'PAYMENT.CAPTURE.DECLINED',
        'PAYMENT.CAPTURE.REFUNDED',
        'PAYMENT.CAPTURE.REVERSED',
        'PAYMENT.AUTHORIZATION.VOIDED',
        'VAULT.PAYMENT-TOKEN.CREATED',
        'VAULT.PAYMENT-TOKEN.DELETED',
        'CUSTOMER.DISPUTE.CREATED',
        'CUSTOMER.DISPUTE.UPDATED',
        'CUSTOMER.DISPUTE.RESOLVED',
    ];

    /**
     * Every stored setting with its default. One list for the plugin, the admin pages and the webhook endpoint.
     *
     * @return array<string, mixed>
     */
    public static function load(PluginSettings $settings): array
    {
        return [
            'paypal_mode' => $settings->get('paypal_mode', self::MODE_SANDBOX),
            'test_client_id' => $settings->get('test_client_id', ''),
            'test_secret' => $settings->get('test_secret', ''),
            'live_client_id' => $settings->get('live_client_id', ''),
            'live_secret' => $settings->get('live_secret', ''),
            'method_name' => $settings->get('method_name', self::DEFAULT_METHOD_NAME),
            'method_description' => $settings->get('method_description', self::DEFAULT_METHOD_DESCRIPTION),
            'method_enabled' => $settings->bool('method_enabled', true),
            'redirect_notice' => $settings->get('redirect_notice', self::DEFAULT_REDIRECT_NOTICE),
            'checkout_mode' => self::normalizeChoice((string) $settings->get('checkout_mode', self::CHECKOUT_REDIRECT), [self::CHECKOUT_REDIRECT, self::CHECKOUT_BUTTONS], self::CHECKOUT_REDIRECT),
            'buttons_notice' => $settings->get('buttons_notice', self::DEFAULT_BUTTONS_NOTICE),
            'enable_paylater' => $settings->bool('enable_paylater', true),
            'enable_venmo' => $settings->bool('enable_venmo', true),
            'enable_card_button' => $settings->bool('enable_card_button', true),
            'enable_card_fields' => $settings->bool('enable_card_fields', false),
            'button_color' => self::normalizeChoice((string) $settings->get('button_color', 'gold'), self::BUTTON_COLORS, 'gold'),
            'button_shape' => self::normalizeChoice((string) $settings->get('button_shape', 'rect'), self::BUTTON_SHAPES, 'rect'),
            'button_label' => self::normalizeChoice((string) $settings->get('button_label', 'paypal'), self::BUTTON_LABELS, 'paypal'),
            'button_layout' => self::normalizeChoice((string) $settings->get('button_layout', 'vertical'), self::BUTTON_LAYOUTS, 'vertical'),
            'paylater_messages' => $settings->bool('paylater_messages', false),
            'payment_action' => self::normalizeChoice((string) $settings->get('payment_action', self::ACTION_CAPTURE), [self::ACTION_CAPTURE, self::ACTION_AUTHORIZE], self::ACTION_CAPTURE),
            'vault_enabled' => $settings->bool('vault_enabled', true),
            'vault_unavailable_at' => (string) $settings->get('vault_unavailable_at', ''),
            'vault_unavailable_message' => (string) $settings->get('vault_unavailable_message', ''),
            'success_status' => $settings->get('success_status', 'processing'),
            'fail_cancel_status' => $settings->get('fail_cancel_status', 'cancelled'),
            'webhook_id' => $settings->get('webhook_id', ''),
            'webhook_created_at' => (string) $settings->get('webhook_created_at', ''),
            'credentials_checked_at' => $settings->get('credentials_checked_at', ''),
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function normalizeChoice(string $value, array $allowed, string $fallback): string
    {
        $value = strtolower(trim($value));

        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function usesButtons(array $values): bool
    {
        return ($values['checkout_mode'] ?? self::CHECKOUT_REDIRECT) === self::CHECKOUT_BUTTONS;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function authorizeOnly(array $values): bool
    {
        return ($values['payment_action'] ?? self::ACTION_CAPTURE) === self::ACTION_AUTHORIZE;
    }

    /**
     * Save PayPal / card for later charges: on unless the merchant switched it off or PayPal refused it for this account.
     *
     * @param  array<string, mixed>  $values
     */
    public static function vaultActive(array $values): bool
    {
        return ! empty($values['vault_enabled']) && trim((string) ($values['vault_unavailable_at'] ?? '')) === '';
    }

    public static function sdkHost(): string
    {
        return 'https://www.paypal.com/sdk/js';
    }

    public static function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));

        return $mode === self::MODE_PRODUCTION ? self::MODE_PRODUCTION : self::MODE_SANDBOX;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function isSandbox(array $values): bool
    {
        return self::normalizeMode((string) ($values['paypal_mode'] ?? self::MODE_SANDBOX)) === self::MODE_SANDBOX;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function apiHost(array $values): string
    {
        return self::isSandbox($values)
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function clientId(array $values): string
    {
        return trim((string) (
            self::isSandbox($values)
                ? ($values['test_client_id'] ?? '')
                : ($values['live_client_id'] ?? '')
        ));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function secret(array $values): string
    {
        return trim((string) (
            self::isSandbox($values)
                ? ($values['test_secret'] ?? '')
                : ($values['live_secret'] ?? '')
        ));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function credentialsReady(array $values): bool
    {
        return self::clientId($values) !== '' && self::secret($values) !== '';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function checkoutReady(array $values): bool
    {
        return self::credentialsReady($values) && ! empty($values['method_enabled']);
    }

    public static function normalizeOrderStatus(string $status, string $fallback = 'processing'): string
    {
        $status = trim($status);
        $allowed = array_column(self::orderStatusOptions(), 'value');
        if ($status !== '' && in_array($status, $allowed, true)) {
            return $status;
        }
        $lower = strtolower($status);
        foreach ($allowed as $code) {
            if (strtolower((string) $code) === $lower) {
                return (string) $code;
            }
        }
        if (in_array($fallback, $allowed, true)) {
            return $fallback;
        }

        return (string) ($allowed[0] ?? $fallback);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function orderStatusOptions(): array
    {
        if (class_exists(\App\Domain\Settings\OrderSettings::class)) {
            $choices = \App\Domain\Settings\OrderSettings::statusChoices();
            if ($choices !== []) {
                return $choices;
            }
        }

        return [
            ['value' => 'pending', 'label' => 'Pending'],
            ['value' => 'processing', 'label' => 'Processing'],
            ['value' => 'cancelled', 'label' => 'Cancelled'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, bool>  $maskedSecrets
     * @return array<string, mixed>
     */
    public static function validateAndNormalize(array $values, array $maskedSecrets = []): array
    {
        $mode = self::normalizeMode((string) ($values['paypal_mode'] ?? self::MODE_SANDBOX));
        $errors = [];

        $testClientId = trim((string) ($values['test_client_id'] ?? ''));
        $testSecret = trim((string) ($values['test_secret'] ?? ''));
        $liveClientId = trim((string) ($values['live_client_id'] ?? ''));
        $liveSecret = trim((string) ($values['live_secret'] ?? ''));

        if ($mode === self::MODE_SANDBOX) {
            if ($testClientId === '') {
                $errors['values.test_client_id'] = 'Sandbox Client ID is required.';
            }
            if ($testSecret === '' && empty($maskedSecrets['test_secret'])) {
                $errors['values.test_secret'] = 'Sandbox Secret is required.';
            }
        } else {
            if ($liveClientId === '') {
                $errors['values.live_client_id'] = 'Live Client ID is required.';
            }
            if ($liveSecret === '' && empty($maskedSecrets['live_secret'])) {
                $errors['values.live_secret'] = 'Live Secret is required.';
            }
        }

        $methodNameMap = LocalizedText::map($values['method_name'] ?? null, self::DEFAULT_METHOD_NAME);
        $methodName = LocalizedText::pick($methodNameMap, '');
        if ($methodName === '') {
            $errors['values.method_name'] = 'Checkout label is required.';
        } elseif (LocalizedText::maxLength($methodNameMap) > 80) {
            $errors['values.method_name'] = 'Checkout label must be 80 characters or fewer.';
        }

        $methodDescriptionMap = LocalizedText::map(
            $values['method_description'] ?? null,
            self::DEFAULT_METHOD_DESCRIPTION
        );
        $redirectNoticeMap = LocalizedText::map(
            $values['redirect_notice'] ?? null,
            self::DEFAULT_REDIRECT_NOTICE
        );

        if ($errors !== []) {
            throw new PaypalValidationException($errors);
        }

        return [
            'paypal_mode' => $mode,
            'test_client_id' => $testClientId,
            'test_secret' => $testSecret,
            'live_client_id' => $liveClientId,
            'live_secret' => $liveSecret,
            'method_name' => $methodNameMap,
            'method_description' => $methodDescriptionMap,
            'method_enabled' => array_key_exists('method_enabled', $values)
                ? ! empty($values['method_enabled'])
                : true,
            'redirect_notice' => $redirectNoticeMap,
            'success_status' => self::normalizeOrderStatus((string) ($values['success_status'] ?? 'processing')),
            'fail_cancel_status' => self::normalizeOrderStatus((string) ($values['fail_cancel_status'] ?? 'cancelled'), 'cancelled'),
            'webhook_id' => trim((string) ($values['webhook_id'] ?? '')),
            'checkout_mode' => self::normalizeChoice((string) ($values['checkout_mode'] ?? self::CHECKOUT_REDIRECT), [self::CHECKOUT_REDIRECT, self::CHECKOUT_BUTTONS], self::CHECKOUT_REDIRECT),
            'buttons_notice' => LocalizedText::map($values['buttons_notice'] ?? null, self::DEFAULT_BUTTONS_NOTICE),
            'enable_paylater' => self::boolValue($values, 'enable_paylater', true),
            'enable_venmo' => self::boolValue($values, 'enable_venmo', true),
            'enable_card_button' => self::boolValue($values, 'enable_card_button', true),
            'enable_card_fields' => self::boolValue($values, 'enable_card_fields', false),
            'button_color' => self::normalizeChoice((string) ($values['button_color'] ?? 'gold'), self::BUTTON_COLORS, 'gold'),
            'button_shape' => self::normalizeChoice((string) ($values['button_shape'] ?? 'rect'), self::BUTTON_SHAPES, 'rect'),
            'button_label' => self::normalizeChoice((string) ($values['button_label'] ?? 'paypal'), self::BUTTON_LABELS, 'paypal'),
            'button_layout' => self::normalizeChoice((string) ($values['button_layout'] ?? 'vertical'), self::BUTTON_LAYOUTS, 'vertical'),
            'paylater_messages' => self::boolValue($values, 'paylater_messages', false),
            'payment_action' => self::normalizeChoice((string) ($values['payment_action'] ?? self::ACTION_CAPTURE), [self::ACTION_CAPTURE, self::ACTION_AUTHORIZE], self::ACTION_CAPTURE),
            'vault_enabled' => self::boolValue($values, 'vault_enabled', true),
            // Saving again retries vaulting (for example after PayPal enabled it on the account).
            'vault_unavailable_at' => '',
            'vault_unavailable_message' => '',
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected static function boolValue(array $values, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $values)) {
            return $default;
        }
        $value = $values[$key];
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return ! empty($value);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function persist(
        PluginSettings $settings,
        array $values,
        ?PluginHttp $http = null,
        ?PluginManifest $manifest = null,
    ): void {
        // Only secrets keep prior values when blank. Client IDs stay empty so
        // required-field validation can fail (no silent restore of public ids).
        foreach (self::SECRET_KEYS as $key) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                $existing = $settings->get($key, '');
                if (trim((string) $existing) !== '') {
                    $values[$key] = $existing;
                }
            }
        }

        $masked = [];
        foreach (self::SECRET_KEYS as $key) {
            $masked[$key] = trim((string) $settings->get($key, '')) !== '';
        }

        $normalized = self::validateAndNormalize($values, $masked);
        $normalized['credentials_checked_at'] = (string) $settings->get('credentials_checked_at', '');

        if ($http) {
            $api = new PaypalApi($http, $normalized);
            $test = $api->authenticateTest();
            if (! ($test['ok'] ?? false)) {
                $mode = $normalized['paypal_mode'];
                $prefix = $mode === self::MODE_PRODUCTION ? 'live_' : 'test_';
                $message = (string) ($test['message'] ?? 'PayPal credentials could not be verified.');

                if ($manifest) {
                    PaypalLog::error($manifest, 'settings.authenticateTest', $message);
                }

                throw new PaypalValidationException([
                    'values.'.$prefix.'client_id' => $message,
                    'values.'.$prefix.'secret' => $message,
                ]);
            }

            $normalized['credentials_checked_at'] = gmdate('c');
            if ($manifest) {
                PaypalLog::append(
                    $manifest,
                    'settings.authenticateTest | ok | mode='.$normalized['paypal_mode']
                );
            }
        }

        $settings->fill($normalized);
    }
}
