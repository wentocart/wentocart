<?php

namespace Modules\Weblytic\Wtspaypal;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Support\BasePlugin;
use Modules\Weblytic\Wtspaypal\Http\CancelController;
use Modules\Weblytic\Wtspaypal\Http\ConfigureController;
use Modules\Weblytic\Wtspaypal\Http\DownloadLogController;
use Modules\Weblytic\Wtspaypal\Http\ReturnController;
use Modules\Weblytic\Wtspaypal\Http\TransactionsController;
use Modules\Weblytic\Wtspaypal\Http\WebhookController;
use Modules\Weblytic\Wtspaypal\Http\WebhookSetupController;
use Modules\Weblytic\Wtspaypal\Support\LocalizedText;
use Modules\Weblytic\Wtspaypal\Support\PaypalGateway;
use Modules\Weblytic\Wtspaypal\Support\PaypalOrderSync;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;

/**
 * PayPal Checkout (Orders v2): redirect or Smart Buttons (PayPal, Pay Later, Venmo, cards), capture or
 * authorize-then-capture, vaulted renewals for subscriptions, refunds, disputes and signed webhooks.
 */
class Plugin extends BasePlugin
{
    public function boot(): void
    {
        $this->pages()->admin('configure', ConfigureController::class);
        $this->pages()->admin('settings', ConfigureController::class);
        $this->pages()->admin('transactions', TransactionsController::class);
        $this->pages()->admin('transaction-list', TransactionsController::class);
        $this->pages()->admin('download-log', DownloadLogController::class);
        $this->pages()->admin('webhook-setup', WebhookSetupController::class);
        $this->pages()->front('return', ReturnController::class, false);
        $this->pages()->front('cancel', CancelController::class, false);
        $this->pages()->front('webhook', WebhookController::class, false);
        $this->registerCheckoutPaymentUi();
        $this->registerPayLaterMessages();
        $this->registerOrderHooks();
        $this->registerPaymentDriver();
    }

    protected function registerCheckoutPaymentUi(): void
    {
        $this->slots()->on('storefront.checkout.payment', function (array $context = []) {
            $values = $this->allSettings();
            if (! PaypalSettings::credentialsReady($values) || empty($values['method_enabled'])) {
                return [];
            }
            $extension = $this->ctx->manifest()->id();

            if (! PaypalSettings::usesButtons($values)) {
                $message = LocalizedText::pick($values['redirect_notice'] ?? null, PaypalSettings::DEFAULT_REDIRECT_NOTICE);

                return [[
                    'type' => 'payment_notice',
                    'extension' => $extension,
                    'when' => ['payment_method_code' => PaypalSettings::DRIVER],
                    'variant' => 'info',
                    'text' => $message !== '' ? $message : PaypalSettings::DEFAULT_REDIRECT_NOTICE,
                    'assets' => ['css' => ['assets/checkout-notice.css']],
                ]];
            }

            $hasSubscription = self::contextHasSubscription($context);
            $notice = LocalizedText::pick($values['buttons_notice'] ?? null, PaypalSettings::DEFAULT_BUTTONS_NOTICE);

            return [
                [
                    'type' => 'payment_notice',
                    'extension' => $extension,
                    'when' => ['payment_method_code' => PaypalSettings::DRIVER],
                    'variant' => 'info',
                    'text' => $notice !== '' ? $notice : PaypalSettings::DEFAULT_BUTTONS_NOTICE,
                    'assets' => ['css' => ['assets/checkout-notice.css']],
                ],
                [
                    'type' => 'payment_ui',
                    'extension' => $extension,
                    'when' => ['payment_method_code' => PaypalSettings::DRIVER],
                    'mount' => 'wtspaypal-buttons',
                    'assets' => [
                        'css' => ['assets/checkout-buttons.css'],
                        'js' => ['assets/checkout-buttons.js'],
                    ],
                    'config' => [
                        'client_id' => PaypalSettings::clientId($values),
                        'currency' => strtoupper((string) ($context['currency_code'] ?? '')),
                        // Must match the order intent the server creates (subscriptions are always captured).
                        'intent' => PaypalSettings::authorizeOnly($values) && ! $hasSubscription ? 'authorize' : 'capture',
                        'enable_paylater' => ! empty($values['enable_paylater']) && ! $hasSubscription,
                        'enable_venmo' => ! empty($values['enable_venmo']),
                        'enable_card_button' => ! empty($values['enable_card_button']),
                        'enable_card_fields' => ! empty($values['enable_card_fields']),
                        'color' => (string) $values['button_color'],
                        'shape' => (string) $values['button_shape'],
                        'label' => (string) $values['button_label'],
                        'layout' => (string) $values['button_layout'],
                        'checkout_url' => '/api/v1/checkout',
                    ],
                ],
            ];
        });
    }

    /**
     * Pay Later messages under the product price and in the cart summary (off by default).
     */
    protected function registerPayLaterMessages(): void
    {
        $this->slots()->on('storefront.product.below_trust', function (array $ctx = []) {
            return $this->payLaterWidget('product', (float) ($ctx['price'] ?? 0), (string) ($ctx['currency'] ?? ''));
        });
        $this->slots()->on('storefront.cart.sidebar', function (array $ctx = []) {
            $currency = '';
            try {
                $currency = \App\Domain\Localization\Money::currentCode();
            } catch (\Throwable) {
                $currency = '';
            }

            return $this->payLaterWidget('cart', (float) ($ctx['grand_total'] ?? 0), $currency);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function payLaterWidget(string $placement, float $amount, string $currency): array
    {
        $values = $this->allSettings();
        if (! PaypalSettings::checkoutReady($values) || empty($values['paylater_messages']) || empty($values['enable_paylater']) || $amount <= 0) {
            return [];
        }

        return [[
            'type' => 'widget',
            'id' => 'wtspaypal-paylater-'.$placement,
            'data' => [
                'client-id' => PaypalSettings::clientId($values),
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => strtoupper($currency),
                'placement' => $placement,
            ],
            'css' => ['assets/paylater-messages.css'],
            'js' => ['assets/paylater-messages.js'],
        ]];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected static function contextHasSubscription(array $context): bool
    {
        $cart = $context['cart'] ?? null;
        try {
            if (is_object($cart) && method_exists($cart, 'items')) {
                return $cart->items()->whereNotNull('subscription_plan_id')->exists();
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    protected function registerOrderHooks(): void
    {
        $this->slots()->on('admin.order.show', function (array $ctx) {
            $orderId = (int) ($ctx['id'] ?? 0);
            if ($orderId <= 0) {
                return [];
            }
            $order = Order::query()->find($orderId);
            if (! $order || data_get($order->payment_details, 'gateway.driver') !== PaypalSettings::DRIVER) {
                return [];
            }

            return [[
                'type' => 'card',
                'title' => 'PayPal',
                'text' => implode("\n", self::orderCardLines(is_array(data_get($order->payment_details, 'gateway')) ? data_get($order->payment_details, 'gateway') : [], (string) $order->currency_code))
                    ?: 'PayPal payment details are stored on this order.',
            ]];
        });

        try {
            $this->registerAuthorizationHooks();
        } catch (\InvalidArgumentException) {
            // An older installed manifest without these hooks: payments still work, authorizations need a reinstall.
        }
    }

    protected function registerAuthorizationHooks(): void
    {
        // AUTHORIZE intent: core creates the order as 'authorized' (older cores placed it as paid: flip it).
        // Either way, leave the merchant a note about capturing in time.
        $this->hooks()->listen('checkout.order.placed', function (array $payload) {
            $orderId = (int) data_get($payload, 'order.id', 0);
            $order = $orderId > 0 ? Order::query()->find($orderId) : null;
            if (! $order
                || data_get($order->payment_details, 'gateway.driver') !== PaypalSettings::DRIVER
                || data_get($order->payment_details, 'gateway.authorization_status') !== 'authorized'
                || ! in_array($order->payment_status, ['paid', 'authorized'], true)) {
                return null;
            }
            if ($order->payment_status === 'paid') {
                $order->updateTrusted([
                    'payment_status' => 'authorized',
                    'amount_paid' => 0,
                    'amount_due' => $order->grand_total,
                ]);
            }
            $expires = (string) data_get($order->payment_details, 'gateway.auth_expires_at', '');
            PaypalOrderSync::note($order, 'PayPal payment authorized, not captured yet. Capture it from this order'
                .($expires !== '' ? ' before '.substr($expires, 0, 10) : ' within 29 days')
                .' (best within 3 days). Cancelling the order voids the authorization.');

            return null;
        });

        // Cancelling an order releases a held PayPal authorization.
        $this->actions()->after('order.cancel', function (array $payload) {
            $orderId = (int) ($payload['id'] ?? 0);
            $order = $orderId > 0 ? Order::query()->find($orderId) : null;
            if (! $order
                || data_get($order->payment_details, 'gateway.driver') !== PaypalSettings::DRIVER
                || data_get($order->payment_details, 'gateway.authorization_status') !== 'authorized') {
                return null;
            }
            $gateway = $this->gateway();
            if ($gateway) {
                $gateway->voidAuthorization($order);
            }

            return null;
        });
    }

    /**
     * @param  array<string, mixed>  $g
     * @return list<string>
     */
    public static function orderCardLines(array $g, string $orderCurrency = ''): array
    {
        $currency = (string) (($g['currency'] ?? '') ?: $orderCurrency);
        $money = static fn ($v) => number_format((float) $v, 2, '.', '').($currency !== '' ? ' '.$currency : '');
        $lines = [];
        foreach ([
            'paypal_order_id' => 'PayPal order',
            'capture_id' => 'Capture',
            'authorization_id' => 'Authorization',
            'payer_email' => 'Payer',
            'trans_status' => 'Status',
        ] as $key => $label) {
            if (trim((string) ($g[$key] ?? '')) !== '') {
                $lines[] = $label.': '.$g[$key];
            }
        }
        if (($g['authorization_status'] ?? '') === 'authorized' && ! empty($g['auth_expires_at'])) {
            $lines[] = 'Capture before: '.substr((string) $g['auth_expires_at'], 0, 10).' (honor period ends '.substr((string) ($g['honor_until'] ?? ''), 0, 10).')';
        }
        if (isset($g['fee'])) {
            $lines[] = 'PayPal fee: '.$money($g['fee']);
        }
        if (isset($g['net'])) {
            $lines[] = 'Net: '.$money($g['net']);
        }
        if ((float) ($g['refunded_amount'] ?? 0) > 0) {
            $lines[] = 'Refunded: '.$money($g['refunded_amount']);
        }
        if (! empty($g['reversed'])) {
            $lines[] = 'Reversed by PayPal (chargeback / reversal)';
        }
        $dispute = $g['dispute'] ?? null;
        if (is_array($dispute) && $dispute !== []) {
            $lines[] = 'Dispute: '.str_replace('_', ' ', (string) ($dispute['status'] ?? 'open'))
                .(! empty($dispute['reason']) ? ' ('.str_replace('_', ' ', (string) $dispute['reason']).')' : '')
                .(isset($dispute['amount']) ? ' '.$money($dispute['amount']) : '');
        }
        if (! empty($g['vault_saved'])) {
            $lines[] = 'Payment method saved for renewals';
        } elseif (! empty($g['vault_pending'])) {
            $lines[] = 'Saving payment method for renewals: waiting for PayPal';
        }
        if (! empty($g['renewal'])) {
            $lines[] = 'Subscription renewal charged with a saved PayPal method';
        }

        return $lines;
    }

    protected function registerPaymentDriver(): void
    {
        $values = $this->allSettings();
        $ready = PaypalSettings::credentialsReady($values);
        $enabled = $ready && ! empty($values['method_enabled']);
        // payment_methods columns are monolingual — sync shop default language.
        $name = LocalizedText::pickDefault(
            $values['method_name'] ?? null,
            PaypalSettings::DEFAULT_METHOD_NAME
        );
        $description = LocalizedText::pickDefault(
            $values['method_description'] ?? null,
            PaypalSettings::DEFAULT_METHOD_DESCRIPTION
        );

        if ($ready) {
            $gateway = $this->gateway();
            if ($gateway) {
                $this->payments()->register($gateway);
            }
        }

        $this->payments()->syncMethod(PaypalSettings::DRIVER, [
            'name' => $name !== '' ? $name : PaypalSettings::DEFAULT_METHOD_NAME,
            'description' => $description !== '' ? $description : PaypalSettings::DEFAULT_METHOD_DESCRIPTION,
            'driver' => PaypalSettings::DRIVER,
            'is_enabled' => $enabled,
            'position' => 15,
            'config' => [
                'extension' => $this->ctx->manifest()->id(),
            ],
        ]);
    }

    protected function gateway(): ?PaypalGateway
    {
        $values = $this->allSettings();
        if (! PaypalSettings::credentialsReady($values)) {
            return null;
        }

        return new PaypalGateway(
            http: $this->http(),
            values: $values,
            manifest: $this->ctx->manifest(),
            settings: $this->settings(),
        );
    }

    public function adminSchema(): array
    {
        // Use the extension-owned ConfigureController instead of the generic
        // Extensions settings form so the PayPal secrets and validation follow
        // the module form's values payload.
        return ['title' => 'PayPal'];
    }

    public function saveSettings(array $values): void
    {
        PaypalSettings::persist(
            $this->settings(),
            $values,
            $this->http(),
            $this->ctx->manifest(),
        );
        // Re-sync method label/enabled after save.
        $this->registerPaymentDriver();
    }

    /**
     * @return array<string, mixed>
     */
    public function allSettings(): array
    {
        return PaypalSettings::load($this->settings());
    }

    /**
     * @param  array<string, mixed>  $values  current settings (for status notices)
     * @return array<string, mixed>
     */
    public static function settingsDocument(
        string $downloadLogHref = '/admin/extensions/weblytic/wtspaypal/download-log',
        array $values = [],
    ): array {
        $webhook = url('/module/weblytic/wtspaypal/webhook');
        $vaultNotice = [];
        if (trim((string) ($values['vault_unavailable_at'] ?? '')) !== '') {
            $vaultNotice[] = [
                'type' => 'alert',
                'title' => 'PayPal did not allow saving payment methods',
                'text' => 'Subscriptions still work: renewal customers get an email with a payment link instead of an automatic charge. '
                    .'Ask PayPal to enable "Vaulting" (save payment methods) on your business account, then click Save to try again.'
                    .(trim((string) ($values['vault_unavailable_message'] ?? '')) !== '' ? ' PayPal said: '.$values['vault_unavailable_message'] : ''),
            ];
        }

        return [
            'title' => 'PayPal configuration',
            'layout' => 'tabs',
            'nav' => self::primaryNav('configuration'),
            'tabs' => [
                [
                    'id' => 'general',
                    'label' => 'Credentials',
                    'icon' => 'settings',
                    'fields' => self::generalFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Where to find these',
                            'text' => 'PayPal Developer Dashboard → Apps & Credentials → your REST app. Use the Sandbox app while testing and the Live app for real payments. Saving checks the keys with PayPal.',
                        ],
                    ],
                ],
                [
                    'id' => 'checkout',
                    'label' => 'Checkout experience',
                    'icon' => 'monitor',
                    'fields' => self::checkoutFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Redirect or buttons',
                            'text' => "Redirect: shoppers click Place order and finish on PayPal's page.\nSmart Buttons: after Place order, PayPal, Pay Later, Venmo and card buttons appear on your checkout page and open in a PayPal window. PayPal only shows the options a shopper is eligible for.\nAdvanced card fields need PayPal approval for advanced card payments on your account.",
                        ],
                    ],
                ],
                [
                    'id' => 'payment_action',
                    'label' => 'Payment action',
                    'icon' => 'card',
                    'fields' => self::paymentActionFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Authorize now, capture later',
                            'text' => "With Authorize only, PayPal holds the money and the order shows as Authorized. Capture it from the order page when you ship. PayPal guarantees the hold for 3 days and allows capture for up to 29 days. Cancelling the order voids the hold.\nSubscription orders are always captured immediately.",
                        ],
                    ],
                ],
                [
                    'id' => 'vault',
                    'label' => 'Subscriptions',
                    'icon' => 'refresh',
                    'fields' => self::vaultFields(),
                    'blocks' => array_merge($vaultNotice, [
                        [
                            'type' => 'section',
                            'title' => 'How renewals work',
                            'text' => "When a signed-in customer buys a subscription, PayPal saves their PayPal account or card (PayPal Vault). Renewals are then charged automatically.\nYour PayPal business account must allow vaulting. If it does not, checkout still works and renewal customers receive a payment link by email.",
                        ],
                    ]),
                ],
                [
                    'id' => 'webhook',
                    'label' => 'Webhooks',
                    'icon' => 'link',
                    'fields' => self::webhookFields($webhook),
                    'blocks' => [
                        [
                            'type' => 'button',
                            'label' => 'Create webhook automatically',
                            'href' => '/admin/modules/weblytic/wtspaypal/webhook-setup',
                            'icon' => 'link',
                            'variant' => 'secondary',
                        ],
                        [
                            'type' => 'section',
                            'title' => 'Why webhooks',
                            'text' => "Webhooks keep orders right when the shopper closes the PayPal window, when you refund in your PayPal account, when a payment is reversed or disputed, and when PayPal finishes saving a payment method.\nThe button above registers this shop's URL with PayPal for the current mode and stores the Webhook ID. To do it by hand, add the URL in the Developer Dashboard, subscribe to the events listed on the setup page, and paste the Webhook ID here. Every event is signature-checked with PayPal.",
                        ],
                    ],
                ],
                [
                    'id' => 'help',
                    'label' => 'Advanced',
                    'icon' => 'help',
                    'fields' => self::orderStatusFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Logs',
                            'text' => 'Every PayPal call and webhook is logged without secrets. Download the log when you contact support.',
                        ],
                        [
                            'type' => 'button',
                            'label' => 'Download Log',
                            'href' => $downloadLogHref,
                            'icon' => 'download',
                            'variant' => 'secondary',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<array{id: string, label: string, href: string, active: bool}>
     */
    public static function primaryNav(string $active = 'configuration'): array
    {
        $items = [
            [
                'id' => 'configuration',
                'label' => 'Configuration',
                'href' => '/admin/modules/weblytic/wtspaypal/configure',
            ],
            [
                'id' => 'transactions',
                'label' => 'Transactions',
                'href' => '/admin/modules/weblytic/wtspaypal/transactions',
            ],
        ];

        return array_map(static function (array $item) use ($active) {
            $item['active'] = $item['id'] === $active;

            return $item;
        }, $items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function generalFields(): array
    {
        return [
            [
                'name' => 'paypal_mode',
                'type' => 'select',
                'label' => 'Payment mode',
                'inline' => true,
                'default' => PaypalSettings::MODE_SANDBOX,
                'options' => [
                    ['value' => PaypalSettings::MODE_SANDBOX, 'label' => 'Sandbox'],
                    ['value' => PaypalSettings::MODE_PRODUCTION, 'label' => 'Production'],
                ],
            ],
            [
                'name' => 'test_client_id',
                'type' => 'text',
                'label' => 'Sandbox REST App Client ID *',
                'required' => true,
                'inline' => true,
                'hint' => 'Get this from PayPal Developer Dashboard → Apps & Credentials → Sandbox.',
                'show_when' => ['field' => 'paypal_mode', 'equals' => PaypalSettings::MODE_SANDBOX],
            ],
            [
                'name' => 'test_secret',
                'type' => 'text',
                'label' => 'Sandbox REST App Secret *',
                'required' => true,
                'inline' => true,
                'hint' => 'Stored REST app Secret is shown here. Replace it to update the credential.',
                'show_when' => ['field' => 'paypal_mode', 'equals' => PaypalSettings::MODE_SANDBOX],
            ],
            [
                'name' => 'live_client_id',
                'type' => 'text',
                'label' => 'Live REST App Client ID *',
                'required' => true,
                'inline' => true,
                'hint' => 'Get this from PayPal Developer Dashboard → Apps & Credentials → Live.',
                'show_when' => ['field' => 'paypal_mode', 'equals' => PaypalSettings::MODE_PRODUCTION],
            ],
            [
                'name' => 'live_secret',
                'type' => 'text',
                'label' => 'Live REST App Secret *',
                'required' => true,
                'inline' => true,
                'hint' => 'Stored REST app Secret is shown here. Replace it to update the credential.',
                'show_when' => ['field' => 'paypal_mode', 'equals' => PaypalSettings::MODE_PRODUCTION],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function checkoutFields(): array
    {
        return [
            [
                'name' => 'method_name',
                'type' => 'text',
                'localized' => true,
                'required' => true,
                'label' => 'Checkout label',
                'inline' => true,
                'default' => PaypalSettings::DEFAULT_METHOD_NAME,
                'hint' => 'Name shown for this method in the checkout payment methods list.',
            ],
            [
                'name' => 'method_description',
                'type' => 'text',
                'localized' => true,
                'label' => 'Checkout description',
                'inline' => true,
                'default' => PaypalSettings::DEFAULT_METHOD_DESCRIPTION,
                'hint' => 'Short description shown next to the method at checkout.',
            ],
            [
                'name' => 'method_enabled',
                'type' => 'toggle',
                'label' => 'Show PayPal on checkout',
                'inline' => true,
                'hint' => 'Requires Client ID and Secret for the selected mode.',
                'default' => true,
            ],
            [
                'name' => 'checkout_mode',
                'type' => 'select',
                'label' => 'Checkout style',
                'inline' => true,
                'default' => PaypalSettings::CHECKOUT_REDIRECT,
                'options' => [
                    ['value' => PaypalSettings::CHECKOUT_REDIRECT, 'label' => 'Redirect to PayPal'],
                    ['value' => PaypalSettings::CHECKOUT_BUTTONS, 'label' => 'Smart Buttons on the checkout page'],
                ],
                'hint' => 'If the buttons cannot load, checkout falls back to the redirect.',
            ],
            [
                'name' => 'redirect_notice',
                'type' => 'textarea',
                'localized' => true,
                'label' => 'Checkout redirect notice',
                'inline' => true,
                'default' => PaypalSettings::DEFAULT_REDIRECT_NOTICE,
                'show_when' => ['field' => 'checkout_mode', 'equals' => PaypalSettings::CHECKOUT_REDIRECT],
            ],
            [
                'name' => 'buttons_notice',
                'type' => 'textarea',
                'localized' => true,
                'label' => 'Checkout buttons notice',
                'inline' => true,
                'default' => PaypalSettings::DEFAULT_BUTTONS_NOTICE,
                'show_when' => ['field' => 'checkout_mode', 'equals' => PaypalSettings::CHECKOUT_BUTTONS],
            ],
            self::buttonsToggle('enable_paylater', 'Pay Later', true, 'Let eligible shoppers pay in instalments. PayPal shows it only where available.'),
            self::buttonsToggle('enable_venmo', 'Venmo', true, 'Shown to eligible US shoppers paying in USD.'),
            self::buttonsToggle('enable_card_button', 'Debit or credit card button', true, 'Guest card payment inside the PayPal window.'),
            self::buttonsToggle('enable_card_fields', 'Advanced card fields', false, 'Card number, expiry and CVV right on your checkout page. Needs advanced card payments approved on your PayPal account; hidden automatically when not available.'),
            self::buttonsSelect('button_color', 'Button color', PaypalSettings::BUTTON_COLORS, 'gold'),
            self::buttonsSelect('button_shape', 'Button shape', PaypalSettings::BUTTON_SHAPES, 'rect'),
            self::buttonsSelect('button_label', 'Button label', PaypalSettings::BUTTON_LABELS, 'paypal'),
            self::buttonsSelect('button_layout', 'Button layout', PaypalSettings::BUTTON_LAYOUTS, 'vertical'),
            [
                'name' => 'paylater_messages',
                'type' => 'toggle',
                'label' => 'Pay Later messages on product and cart pages',
                'inline' => true,
                'default' => false,
                'hint' => 'Shows "Pay in instalments" text from PayPal under the price and in the cart summary. Needs Pay Later on.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function buttonsToggle(string $name, string $label, bool $default, string $hint): array
    {
        return [
            'name' => $name,
            'type' => 'toggle',
            'label' => $label,
            'inline' => true,
            'default' => $default,
            'hint' => $hint,
            'show_when' => ['field' => 'checkout_mode', 'equals' => PaypalSettings::CHECKOUT_BUTTONS],
        ];
    }

    /**
     * @param  list<string>  $choices
     * @return array<string, mixed>
     */
    protected static function buttonsSelect(string $name, string $label, array $choices, string $default): array
    {
        $labels = ['rect' => 'Rectangle', 'pill' => 'Pill', 'sharp' => 'Sharp corners', 'paypal' => 'PayPal', 'checkout' => 'PayPal Checkout', 'buynow' => 'Buy Now', 'pay' => 'Pay with PayPal'];

        return [
            'name' => $name,
            'type' => 'select',
            'label' => $label,
            'inline' => true,
            'default' => $default,
            'options' => array_map(static fn (string $c) => ['value' => $c, 'label' => $labels[$c] ?? ucfirst($c)], $choices),
            'show_when' => ['field' => 'checkout_mode', 'equals' => PaypalSettings::CHECKOUT_BUTTONS],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function paymentActionFields(): array
    {
        return [
            [
                'name' => 'payment_action',
                'type' => 'select',
                'label' => 'Payment action',
                'inline' => true,
                'default' => PaypalSettings::ACTION_CAPTURE,
                'options' => [
                    ['value' => PaypalSettings::ACTION_CAPTURE, 'label' => 'Capture immediately'],
                    ['value' => PaypalSettings::ACTION_AUTHORIZE, 'label' => 'Authorize only, capture later'],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function vaultFields(): array
    {
        return [
            [
                'name' => 'vault_enabled',
                'type' => 'toggle',
                'label' => 'Save PayPal and cards for subscription renewals',
                'inline' => true,
                'default' => true,
                'hint' => 'Only for signed-in customers buying a subscription. Turn off to send renewal payment links instead.',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function orderStatusFields(): array
    {
        $statusOptions = PaypalSettings::orderStatusOptions();

        return [
            [
                'name' => 'success_status',
                'type' => 'select',
                'label' => 'Order status after successful payment',
                'inline' => true,
                'default' => 'processing',
                'options' => $statusOptions,
            ],
            [
                'name' => 'fail_cancel_status',
                'type' => 'select',
                'label' => 'Order status for failed/canceled payment',
                'inline' => true,
                'default' => 'cancelled',
                'hint' => 'Used when a shop order already exists; cancel-before-order leaves the cart intact.',
                'options' => $statusOptions,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function webhookFields(string $webhookUrl): array
    {
        return [
            [
                'name' => 'webhook_url_display',
                'type' => 'readonly',
                'label' => 'Webhook URL',
                'inline' => true,
                'value' => $webhookUrl,
                'copy' => true,
            ],
            [
                'name' => 'webhook_id',
                'type' => 'text',
                'label' => 'PayPal Webhook ID',
                'inline' => true,
                'hint' => 'Required for signature verification. Filled in by "Create webhook automatically", or copy it from the PayPal Developer Dashboard.',
            ],
        ];
    }
}
