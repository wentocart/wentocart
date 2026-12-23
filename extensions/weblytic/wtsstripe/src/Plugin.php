<?php

namespace Modules\Weblytic\Wtsstripe;

use App\Domain\Order\Models\Order;
use App\Domain\Plugin\Support\BasePlugin;
use App\Domain\Plugin\Support\PluginSettings;
use App\Domain\Plugin\PluginManifest;
use App\Domain\Plugin\Support\PluginHttp;
use Modules\Weblytic\Wtsstripe\Http\AuthenticateController;
use Modules\Weblytic\Wtsstripe\Http\DownloadLogController;
use Modules\Weblytic\Wtsstripe\Http\CompleteController;
use Modules\Weblytic\Wtsstripe\Http\IntentController;
use Modules\Weblytic\Wtsstripe\Http\PayController;
use Modules\Weblytic\Wtsstripe\Http\SessionReturnController;
use Modules\Weblytic\Wtsstripe\Http\SettingsController;
use Modules\Weblytic\Wtsstripe\Http\TransactionsController;
use Modules\Weblytic\Wtsstripe\Http\WalletDomainController;
use Modules\Weblytic\Wtsstripe\Http\WebhookSetupController;
use Modules\Weblytic\Wtsstripe\Support\LocalizedText;
use Modules\Weblytic\Wtsstripe\Support\StripeGateway;
use Modules\Weblytic\Wtsstripe\Support\StripeSettings;

class Plugin extends BasePlugin
{
    public function boot(): void
    {
        $this->registerAdminPages();
        $this->registerStorefrontPages();
        $this->registerOrderHooks();
        $this->registerCheckoutPaymentUi();
        $this->registerPaymentDriver();
        $this->registerAdminScripts();
        $this->registerCancelHook();
    }

    /** Release a Stripe authorization (authorize-only payment) when its order is cancelled. */
    protected function registerCancelHook(): void
    {
        try {
            $this->hooks()->listen('action.order.cancel.after', function (array $payload) {
                $orderId = (int) ($payload['id'] ?? $payload['order_id'] ?? 0);
                $order = $orderId > 0 ? Order::query()->withoutGlobalScope('shop')->find($orderId) : null;
                if (! $order || data_get($order->payment_details, 'gateway.driver') !== 'stripe' || ! StripeGateway::isAuthorizedOnly($order)) {
                    return null;
                }
                $gateway = $this->gateway();
                if (! $gateway) {
                    return null;
                }
                try {
                    $result = $gateway->voidAuthorization($order, 'Order cancelled');
                    if ($result->status !== 'paid') {
                        $order->statusHistories()->create([
                            'status' => $order->fresh()->status,
                            'comment' => 'The order was cancelled but the Stripe authorization could not be released: '.($result->message ?: 'unknown error').' Cancel it in the Stripe dashboard.',
                        ]);
                    }
                } catch (\Throwable $e) {
                    report($e);
                }

                return null;
            });
        } catch (\Throwable $e) {
            // An older install without hook.listen approved: authorizations are then released from the order screen.
            report($e);
        }
    }

    protected function registerAdminPages(): void
    {
        $this->pages()->admin('configure', SettingsController::class);
        $this->pages()->admin('settings', SettingsController::class);
        $this->pages()->admin('transactions', TransactionsController::class);
        $this->pages()->admin('transaction-list', TransactionsController::class);
        $this->pages()->admin('download-log', DownloadLogController::class);
        $this->pages()->admin('webhook-setup', WebhookSetupController::class);
        $this->pages()->admin('wallet-domain', WalletDomainController::class);
    }

    protected function registerStorefrontPages(): void
    {
        $this->pages()->front('pay', PayController::class, false);
        $this->pages()->front('complete', CompleteController::class, false);
        $this->pages()->front('intent', IntentController::class, false);
        $this->pages()->front('return', SessionReturnController::class, false);
        $this->pages()->front('authenticate', AuthenticateController::class, false);
    }

    protected function registerOrderHooks(): void
    {
        $this->slots()->on('admin.order.show', function (array $ctx) {
            $orderId = (int) ($ctx['id'] ?? 0);
            if ($orderId <= 0) {
                return [];
            }
            $order = Order::query()->find($orderId);
            if (! $order || data_get($order->payment_details, 'gateway.driver') !== 'stripe') {
                return [];
            }

            $lines = self::orderSummaryLines($order);

            return [[
                'type' => 'card',
                'title' => 'Stripe',
                'text' => $lines !== [] ? implode("\n", $lines) : 'Stripe payment details are stored on this order.',
            ]];
        });
    }

    /**
     * @return list<string>
     */
    public static function orderSummaryLines(Order $order): array
    {
        $g = (array) data_get($order->payment_details, 'gateway', []);
        $currency = strtoupper((string) ($order->currency_code ?: ''));
        $lines = [];
        if (! empty($g['payment_intent'])) {
            $lines[] = 'Payment intent: '.$g['payment_intent'].(! empty($g['livemode']) ? '' : (array_key_exists('livemode', $g) ? ' (test mode)' : ''));
        }
        if (! empty($g['card_brand']) && ! empty($g['card_last4'])) {
            $lines[] = 'Card: '.ucfirst((string) $g['card_brand']).' •••• '.$g['card_last4'];
        }
        if (! empty($g['trans_status'])) {
            $lines[] = 'Stripe status: '.$g['trans_status'];
        }
        if (StripeGateway::isAuthorizedOnly($order)) {
            $lines[] = 'Authorized only: capture the payment before shipping. Stripe releases holds after about 7 days.';
        }
        if (isset($g['fee'], $g['net'])) {
            $feeCurrency = (string) ($g['currency'] ?? $currency);
            $lines[] = 'Stripe fee: '.number_format((float) $g['fee'], 2).' '.$feeCurrency.' · Net: '.number_format((float) $g['net'], 2).' '.$feeCurrency;
        }
        if ((float) ($g['refunded_amount'] ?? 0) > 0) {
            $lines[] = 'Refunded at Stripe: '.number_format((float) $g['refunded_amount'], 2).' '.$currency;
        }
        if (is_array($g['dispute'] ?? null) && ! empty($g['dispute']['status'])) {
            $d = $g['dispute'];
            $lines[] = 'Dispute: '.str_replace('_', ' ', (string) $d['status']).(! empty($d['reason']) ? ' ('.$d['reason'].')' : '')
                .(! empty($d['evidence_due_by']) && in_array($d['status'], ['needs_response', 'warning_needs_response'], true) ? ', respond by '.$d['evidence_due_by'] : '');
        }
        if (! empty($g['saved_payment_method'])) {
            $lines[] = 'Saved for later payments: '.$g['saved_payment_method'];
        }
        if (! empty($g['subscription_renewal'])) {
            $lines[] = ! empty($g['paid_by_order'])
                ? 'Subscription renewal, already paid on order '.$g['paid_by_order']
                : 'Subscription renewal charged off-session';
        }

        return $lines;
    }

    protected function registerCheckoutPaymentUi(): void
    {
        $this->slots()->on('storefront.checkout.payment', function () {
            $formType = StripeSettings::normalizeFormType((string) $this->settings()->get('form_type', StripeSettings::FORM_REDIRECT));
            $values = $this->allSettings();
            $publishable = StripeSettings::publishableKey($values);
            if ($publishable === '') {
                return [];
            }

            if ($formType === StripeSettings::FORM_REDIRECT) {
                $defaultNotice = 'You will be redirected to Stripe\'s website. It is more secure to complete the payment there. Do not leave this page until your order has been completed on our website.';
                $message = LocalizedText::pick(
                    $this->settings()->get('redirect_notice', $defaultNotice),
                    $defaultNotice
                );

                return [[
                    'type' => 'payment_notice',
                    'extension' => $this->ctx->manifest()->id(),
                    'when' => ['payment_method_code' => 'stripe'],
                    'variant' => 'info',
                    'text' => $message !== '' ? $message : 'You will be redirected to Stripe to complete your payment.',
                    'assets' => [
                        'css' => ['assets/checkout-notice.css'],
                    ],
                ]];
            }

            if (! in_array($formType, [StripeSettings::FORM_CARD, StripeSettings::FORM_PAYMENT], true)) {
                return [];
            }

            return [[
                'type' => 'payment_ui',
                'extension' => $this->ctx->manifest()->id(),
                'when' => ['payment_method_code' => 'stripe'],
                'mount' => 'wtsstripe-checkout-inline',
                'assets' => [
                    'css' => ['assets/checkout-inline.css'],
                    'js' => ['assets/checkout-inline.js'],
                ],
                'config' => [
                    'intent_url' => '/api/v1/modules/weblytic/wtsstripe/intent',
                    'complete_url' => '/api/v1/modules/weblytic/wtsstripe/complete',
                    'publishable_key' => $publishable,
                    'form_type' => $formType,
                    'form_layout' => (string) $this->settings()->get('form_layout', 'tabs'),
                    'form_theme' => (string) $this->settings()->get('form_theme', 'stripe'),
                    'spaced_accordion' => $this->settings()->bool('spaced_accordion', false),
                    'test_mode' => StripeSettings::normalizeMode((string) ($values['stripe_mode'] ?? StripeSettings::MODE_SANDBOX)) === StripeSettings::MODE_SANDBOX,
                ],
            ]];
        });
    }

    protected function registerPaymentDriver(): void
    {
        $gateway = $this->gateway();
        if (! $gateway) {
            return;
        }

        $this->payments()->register($gateway);
        $this->payments()->syncMethod('stripe', [
            'name' => LocalizedText::pickDefault($this->settings()->get('method_name', 'Stripe'), 'Stripe') ?: 'Stripe',
            'description' => LocalizedText::pickDefault(
                $this->settings()->get('method_description', 'Pay securely with card via Stripe.'),
                'Pay securely with card via Stripe.'
            ) ?: 'Pay securely with card via Stripe.',
            'driver' => 'stripe',
            'is_enabled' => $this->settings()->bool('method_enabled', true),
            'position' => 10,
            'config' => [
                'extension' => $this->ctx->manifest()->id(),
            ],
        ]);
    }

    protected function gateway(): ?StripeGateway
    {
        return self::makeGateway($this->allSettings(), $this->http(), $this->ctx->manifest());
    }

    /**
     * @param  array<string, mixed>  $values  allSettings()/settingsValues()
     */
    public static function makeGateway(array $values, PluginHttp $http, PluginManifest $manifest): ?StripeGateway
    {
        $secret = StripeSettings::secretKey($values);
        if ($secret === '') {
            return null;
        }

        return new StripeGateway(
            http: $http,
            secretKey: $secret,
            publishableKey: StripeSettings::publishableKey($values),
            webhookSecret: trim((string) ($values['webhook_secret'] ?? '')),
            formType: StripeSettings::normalizeFormType((string) ($values['form_type'] ?? StripeSettings::FORM_REDIRECT)),
            shopName: LocalizedText::pick($values['shop_name'] ?? null, (string) config('wento.name', 'Shop')) ?: 'Shop',
            shopDescription: LocalizedText::pick($values['shop_description'] ?? null, ''),
            successStatus: StripeSettings::normalizeOrderStatus((string) ($values['success_status'] ?? 'processing')),
            failCancelStatus: StripeSettings::normalizeOrderStatus((string) ($values['fail_cancel_status'] ?? 'cancelled'), 'cancelled'),
            manifest: $manifest,
            paymentAction: StripeSettings::normalizePaymentAction((string) ($values['payment_action'] ?? StripeSettings::ACTION_CAPTURE)),
            saveCards: (bool) ($values['save_cards'] ?? true),
            showSavedCards: (bool) ($values['show_saved_cards'] ?? true),
            descriptorSuffix: StripeSettings::normalizeDescriptorSuffix((string) ($values['statement_descriptor_suffix'] ?? '')),
        );
    }

    /**
     * Every setting the gateway and pages need, for controllers that do not have the plugin instance.
     *
     * @return array<string, mixed>
     */
    public static function settingsValues(PluginSettings $settings): array
    {
        return [
            'stripe_mode' => $settings->get('stripe_mode', StripeSettings::MODE_SANDBOX),
            'test_publishable_key' => $settings->get('test_publishable_key', ''),
            'test_secret_key' => $settings->get('test_secret_key', ''),
            'live_publishable_key' => $settings->get('live_publishable_key', ''),
            'live_secret_key' => $settings->get('live_secret_key', ''),
            'webhook_secret' => $settings->get('webhook_secret', ''),
            'form_type' => $settings->get('form_type', StripeSettings::FORM_REDIRECT),
            'form_layout' => $settings->get('form_layout', 'tabs'),
            'form_theme' => $settings->get('form_theme', 'stripe'),
            'spaced_accordion' => $settings->bool('spaced_accordion', false),
            'shop_name' => $settings->get('shop_name', config('wento.name', 'Shop')),
            'shop_description' => $settings->get('shop_description', ''),
            'redirect_notice' => $settings->get('redirect_notice', ''),
            'method_name' => $settings->get('method_name', 'Stripe'),
            'method_description' => $settings->get('method_description', ''),
            'method_enabled' => $settings->bool('method_enabled', true),
            'success_status' => $settings->get('success_status', 'processing'),
            'fail_cancel_status' => $settings->get('fail_cancel_status', 'cancelled'),
            'payment_action' => $settings->get('payment_action', StripeSettings::ACTION_CAPTURE),
            'save_cards' => $settings->bool('save_cards', true),
            'show_saved_cards' => $settings->bool('show_saved_cards', true),
            'statement_descriptor_suffix' => $settings->get('statement_descriptor_suffix', ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function allSettings(): array
    {
        return self::settingsValues($this->settings());
    }

    public function adminSchema(): array
    {
        return [
            'title' => 'Stripe',
        ];
    }

    /**
     * Main tabs shared by Configuration and Transactions screens.
     *
     * @return list<array{id: string, label: string, href: string, active: bool}>
     */
    public static function primaryNav(string $active = 'configuration'): array
    {
        $items = [
            [
                'id' => 'configuration',
                'label' => 'Configuration',
                'href' => '/admin/modules/weblytic/wtsstripe/configure',
            ],
            [
                'id' => 'transactions',
                'label' => 'Transactions',
                'href' => '/admin/modules/weblytic/wtsstripe/transaction-list',
            ],
        ];

        return array_map(static function (array $item) use ($active) {
            $item['active'] = $item['id'] === $active;

            return $item;
        }, $items);
    }

    /**
     * @return array<string, mixed>
     */
    public static function settingsDocument(string $downloadLogHref = '/admin/extensions/weblytic/wtsstripe/download-log'): array
    {
        $webhook = url('/api/v1/payments/stripe/webhook');

        return [
            'title' => 'Stripe',
            'layout' => 'tabs',
            'nav' => self::primaryNav('configuration'),
            'tabs' => [
                [
                    'id' => 'general',
                    'label' => 'Keys',
                    'icon' => 'lock',
                    'hint' => 'Test with Sandbox keys first, then switch to Production with your live keys.',
                    'fields' => self::generalFields(),
                ],
                [
                    'id' => 'form',
                    'label' => 'Checkout experience',
                    'icon' => 'monitor',
                    'hint' => 'How Stripe looks at checkout. Apple Pay, Google Pay and Link appear automatically with Redirect to Stripe and Payment element.',
                    'fields' => array_merge(self::formFields(), [self::showOnCheckoutField()]),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Wallets: Apple Pay, Google Pay, Link',
                            'text' => "Redirect to Stripe: wallets work without any setup.\n"
                                ."Payment element: turn the wallets on in your Stripe dashboard (Settings → Payment methods) and register this shop's domain. The Card element shows cards only.\n"
                                ."Wallets only show on HTTPS, in a supported browser, to shoppers who have a wallet set up.",
                        ],
                        [
                            'type' => 'button',
                            'label' => 'Register this domain for wallets',
                            'href' => '/admin/modules/weblytic/wtsstripe/wallet-domain',
                            'icon' => 'globe',
                            'variant' => 'secondary',
                        ],
                    ],
                ],
                [
                    'id' => 'payment_action',
                    'label' => 'Payment action',
                    'icon' => 'card',
                    'hint' => 'Take the money at checkout, or only hold it on the card and capture it from the order when you ship.',
                    'fields' => self::paymentActionFields(),
                ],
                [
                    'id' => 'saved_cards',
                    'label' => 'Saved cards & subscriptions',
                    'icon' => 'refresh',
                    'hint' => 'Signed-in customers can keep a card for next time. Subscriptions always keep the card so renewals are charged automatically.',
                    'fields' => self::savedCardFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'How renewals are charged',
                            'text' => "When a cart holds a subscription and the shopper is signed in, Stripe keeps the card (or other reusable method) for later payments.\n"
                                ."Each renewal is charged in the background. If the bank asks the customer to confirm (3-D Secure), they get a link to a secure page to finish the payment.\n"
                                ."Guests cannot buy subscriptions with automatic renewals: they have no account to keep the card on.",
                        ],
                    ],
                ],
                [
                    'id' => 'webhook',
                    'label' => 'Webhooks',
                    'icon' => 'link',
                    'hint' => 'Stripe tells the shop about payments, refunds and disputes through this URL. Required.',
                    'fields' => self::webhookFields($webhook),
                    'blocks' => [
                        [
                            'type' => 'button',
                            'label' => 'Set up webhook automatically',
                            'href' => '/admin/modules/weblytic/wtsstripe/webhook-setup',
                            'icon' => 'link',
                            'variant' => 'primary',
                        ],
                        [
                            'type' => 'section',
                            'title' => 'Webhook events',
                            'text' => "The button above creates the endpoint in your Stripe account for the current mode and saves its signing secret. To do it by hand, add the URL in Stripe (Developers → Webhooks) with these events:\n\n"
                                .implode("\n", StripeSettings::WEBHOOK_EVENTS),
                        ],
                    ],
                ],
                [
                    'id' => 'advanced',
                    'label' => 'Advanced',
                    'icon' => 'settings',
                    'fields' => self::advancedFields(),
                    'blocks' => [
                        [
                            'type' => 'section',
                            'title' => 'Test card numbers',
                            'text' => 'Use any future expiry date and any CVC in Sandbox mode.',
                        ],
                        [
                            'type' => 'table',
                            'columns' => [
                                ['key' => 'number', 'label' => 'Number'],
                                ['key' => 'type', 'label' => 'Card type'],
                            ],
                            'rows' => [
                                ['number' => '4242424242424242', 'type' => 'Visa'],
                                ['number' => '5555555555554444', 'type' => 'MasterCard'],
                                ['number' => '378282246310005', 'type' => 'American Express'],
                                ['number' => '4000002760003184', 'type' => 'Visa (3D Secure required)'],
                                ['number' => '4000002500003155', 'type' => 'Visa (3D Secure once, then saved for renewals)'],
                                ['number' => '4000000000003063', 'type' => 'Visa (3D Secure required)'],
                                ['number' => '4000000000000259', 'type' => 'Visa (payment is disputed)'],
                            ],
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
     * @return list<array<string, mixed>>
     */
    public static function paymentActionFields(): array
    {
        return array_merge([
            [
                'name' => 'payment_action',
                'type' => 'radio',
                'label' => 'Payment action',
                'inline' => true,
                'default' => StripeSettings::ACTION_CAPTURE,
                'hint' => 'Authorize only holds the amount on the card. Capture it from the order (Payment panel) before shipping; Stripe releases uncaptured holds after about 7 days. Cancelling the order releases the hold. Subscriptions are always charged immediately.',
                'options' => [
                    ['value' => StripeSettings::ACTION_CAPTURE, 'label' => 'Capture immediately'],
                    ['value' => StripeSettings::ACTION_AUTHORIZE, 'label' => 'Authorize only'],
                ],
            ],
        ], self::orderStatusFields());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function savedCardFields(): array
    {
        return [
            [
                'name' => 'save_cards',
                'type' => 'toggle',
                'label' => 'Offer "Save card for next time"',
                'inline' => true,
                'default' => true,
                'hint' => 'Signed-in customers can choose to keep their card with Stripe for faster checkout. The card number never reaches your server.',
            ],
            [
                'name' => 'show_saved_cards',
                'type' => 'toggle',
                'label' => 'Show saved cards at checkout',
                'inline' => true,
                'default' => true,
                'hint' => 'Returning customers can pay with a card they saved before (Redirect to Stripe and Payment element).',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function advancedFields(): array
    {
        return [
            [
                'name' => 'statement_descriptor_suffix',
                'type' => 'text',
                'label' => 'Statement descriptor suffix',
                'inline' => true,
                'hint' => 'Added after your Stripe account\'s descriptor on the customer\'s card statement, for example an order hint or shop name. Up to 22 Latin characters; leave empty to use Stripe\'s default.',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function generalFields(): array
    {
        return self::keyFields();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function formFields(): array
    {
        return [
            [
                'name' => 'form_type',
                'type' => 'radio',
                'label' => 'Payment type',
                'inline' => true,
                'default' => StripeSettings::FORM_REDIRECT,
                'hint' => 'Choose how customers pay: hosted Stripe Checkout, on-site card form, or Payment Element with multiple methods.',
                'options' => [
                    ['value' => StripeSettings::FORM_REDIRECT, 'label' => 'Redirect to Stripe'],
                    ['value' => StripeSettings::FORM_CARD, 'label' => 'Card element'],
                    ['value' => StripeSettings::FORM_PAYMENT, 'label' => 'Payment element'],
                ],
            ],
            [
                'name' => 'shop_name',
                'type' => 'text',
                'localized' => true,
                'label' => 'Shop name',
                'inline' => true,
                'hint' => 'Display name on the Stripe hosted checkout form. Translate per shop language.',
                'show_when' => ['field' => 'form_type', 'equals' => StripeSettings::FORM_REDIRECT],
            ],
            [
                'name' => 'shop_description',
                'type' => 'textarea',
                'localized' => true,
                'label' => 'Shop description',
                'inline' => true,
                'hint' => 'Description on the Stripe hosted checkout form. Translate per shop language.',
                'show_when' => ['field' => 'form_type', 'equals' => StripeSettings::FORM_REDIRECT],
            ],
            [
                'name' => 'redirect_notice',
                'type' => 'textarea',
                'localized' => true,
                'label' => 'Redirect checkout message',
                'inline' => true,
                'hint' => 'Shown on checkout when customers pay with Stripe redirect. Translate per shop language.',
                'default' => 'You will be redirected to Stripe\'s website. It is more secure to complete the payment there. Do not leave this page until your order has been completed on our website.',
                'show_when' => ['field' => 'form_type', 'equals' => StripeSettings::FORM_REDIRECT],
            ],
            [
                'name' => 'form_layout',
                'type' => 'select',
                'label' => 'Payment form layout',
                'inline' => true,
                'default' => 'tabs',
                'hint' => 'How payment methods are arranged in the Payment Element form.',
                'options' => [
                    ['value' => 'accordion', 'label' => 'Accordion without radio buttons'],
                    ['value' => 'radio', 'label' => 'Accordion with radio buttons'],
                    ['value' => 'tabs', 'label' => 'Tabs'],
                ],
                'show_when' => ['field' => 'form_type', 'equals' => StripeSettings::FORM_PAYMENT],
            ],
            [
                'name' => 'spaced_accordion',
                'type' => 'toggle',
                'label' => 'Spaced between accordion items',
                'inline' => true,
                'default' => false,
                'hint' => 'Adds extra spacing between accordion items when using an accordion layout.',
                'show_when_all' => [
                    ['field' => 'form_type', 'equals' => StripeSettings::FORM_PAYMENT],
                    ['field' => 'form_layout', 'in' => ['accordion', 'radio']],
                ],
            ],
            [
                'name' => 'form_theme',
                'type' => 'select',
                'label' => 'Payment form theme',
                'inline' => true,
                'default' => 'stripe',
                'hint' => 'Visual theme applied to the on-site Stripe payment form.',
                'options' => [
                    ['value' => 'stripe', 'label' => 'Stripe'],
                    ['value' => 'flat', 'label' => 'Flat'],
                    ['value' => 'night', 'label' => 'Night'],
                ],
                'show_when' => ['field' => 'form_type', 'equals' => StripeSettings::FORM_PAYMENT],
            ],
            [
                'name' => 'method_name',
                'type' => 'text',
                'localized' => true,
                'required' => true,
                'label' => 'Checkout label',
                'inline' => true,
                'default' => 'Stripe',
                'hint' => 'Name shown for Stripe in the checkout payment methods list.',
            ],
            [
                'name' => 'method_description',
                'type' => 'textarea',
                'localized' => true,
                'label' => 'Checkout description',
                'inline' => true,
                'default' => 'Pay securely with card via Stripe.',
                'hint' => 'Short description shown next to Stripe at checkout.',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function orderStatusFields(): array
    {
        $statusOptions = StripeSettings::orderStatusOptions();

        return [
            [
                'name' => 'success_status',
                'type' => 'select',
                'label' => 'Order status in case of successful payment',
                'inline' => true,
                'default' => 'processing',
                'hint' => 'Order status applied automatically when Stripe confirms a successful payment.',
                'options' => $statusOptions,
            ],
            [
                'name' => 'fail_cancel_status',
                'type' => 'select',
                'label' => 'Order status in case of a Failed/Canceled payment',
                'inline' => true,
                'default' => 'cancelled',
                'hint' => 'Order status applied when payment fails or the customer cancels.',
                'options' => $statusOptions,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function showOnCheckoutField(): array
    {
        return [
            'name' => 'method_enabled',
            'type' => 'toggle',
            'label' => 'Show Stripe on checkout',
            'inline' => true,
            'hint' => 'Turn off to hide Stripe without uninstalling the extension.',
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
                'hint' => 'Subscribe to webhook events by registering this notification URL in Stripe.',
            ],
            [
                'name' => 'webhook_secret',
                'type' => 'password',
                'label' => 'Webhook signing secret',
                'inline' => true,
                'hint' => 'Filled in by "Set up webhook automatically", or copy it from Stripe (Developers → Webhooks → Signing secret, whsec_…). Saved secrets stay hidden; leave blank to keep the stored one.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function persistSettings(PluginSettings $settings, array $values): void
    {
        foreach (['test_secret_key', 'live_secret_key', 'webhook_secret'] as $key) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                $existing = $settings->get($key, '');
                if (trim((string) $existing) !== '') {
                    $values[$key] = $existing;
                }
            }
        }

        $masked = [];
        foreach (array_merge(self::keyFields(), self::webhookFields('')) as $field) {
            if (($field['type'] ?? '') !== 'password') {
                continue;
            }
            $key = $field['name'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }
            $stored = trim((string) $settings->get($key, ''));
            $masked[$key] = $stored !== '';
        }

        // Validate before fill so invalid required keys never persist.
        $normalized = StripeSettings::validateAndNormalize($values, $masked);
        $settings->fill($normalized);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function keyFields(): array
    {
        return [
            [
                'name' => 'stripe_mode',
                'type' => 'select',
                'label' => 'Stripe mode',
                'inline' => true,
                'default' => StripeSettings::MODE_SANDBOX,
                'hint' => 'Use Sandbox for testing. Switch to Production when accepting live payments.',
                'options' => [
                    ['value' => StripeSettings::MODE_SANDBOX, 'label' => 'Sandbox'],
                    ['value' => StripeSettings::MODE_PRODUCTION, 'label' => 'Production'],
                ],
                'link' => [
                    'text' => 'Click here to generate the key',
                    'href_field' => 'stripe_mode',
                    'href' => [
                        StripeSettings::MODE_SANDBOX => 'https://dashboard.stripe.com/test/apikeys',
                        StripeSettings::MODE_PRODUCTION => 'https://dashboard.stripe.com/apikeys',
                    ],
                ],
            ],
            [
                'name' => 'test_publishable_key',
                'type' => 'text',
                'label' => 'Stripe sandbox publishable key',
                'inline' => true,
                'required' => true,
                'hint' => 'Test publishable key from Stripe Dashboard (starts with pk_test_).',
                'show_when' => ['field' => 'stripe_mode', 'equals' => StripeSettings::MODE_SANDBOX],
            ],
            [
                'name' => 'test_secret_key',
                'type' => 'password',
                'label' => 'Stripe sandbox secret key',
                'inline' => true,
                'required' => true,
                'hint' => 'Test secret key from Stripe Dashboard (starts with sk_test_). Never share this key.',
                'show_when' => ['field' => 'stripe_mode', 'equals' => StripeSettings::MODE_SANDBOX],
            ],
            [
                'name' => 'live_publishable_key',
                'type' => 'text',
                'label' => 'Stripe live publishable key',
                'inline' => true,
                'required' => true,
                'hint' => 'Live publishable key from Stripe Dashboard (starts with pk_live_).',
                'show_when' => ['field' => 'stripe_mode', 'equals' => StripeSettings::MODE_PRODUCTION],
            ],
            [
                'name' => 'live_secret_key',
                'type' => 'password',
                'label' => 'Stripe live secret key',
                'inline' => true,
                'required' => true,
                'hint' => 'Live secret key from Stripe Dashboard (starts with sk_live_). Never share this key.',
                'show_when' => ['field' => 'stripe_mode', 'equals' => StripeSettings::MODE_PRODUCTION],
            ],
        ];
    }

    public function saveSettings(array $values): void
    {
        self::persistSettings($this->settings(), $values);
    }

    protected function registerAdminScripts(): void
    {
        $this->adminAssets([
            'css' => ['assets/admin-form.css'],
            'js' => ['assets/admin-transactions.js'],
        ]);
    }
}
