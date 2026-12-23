<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Support\PaypalGateway;
use Modules\Weblytic\Wtspaypal\Support\PaypalSettings;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Module front controller for PayPal webhooks.
 * Public URL: /module/weblytic/wtspaypal/webhook
 */
class WebhookController extends ModuleController
{
    public function indexResponse(ModuleRequest $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'message' => 'PayPal webhook front controller ready. Providers must POST signed events here.',
            'extension' => 'weblytic/wtspaypal',
            'controller' => 'webhook',
            'handler' => 'extensions/weblytic/wtspaypal/src/Http/WebhookController.php',
        ]);
    }

    public function storeResponse(ModuleRequest $request): JsonResponse
    {
        $http = request();
        $body = (string) $http->getContent();
        $headers = $http->headers->all();

        $gateway = new PaypalGateway(
            http: $this->http(),
            values: $this->paypalValues(),
            manifest: $this->ctx->manifest(),
            settings: $this->settings(),
        );

        $result = $gateway->handleWebhook($body, $headers);
        $status = ($result['ok'] ?? false) ? 200 : 400;

        return response()->json($result, $status);
    }

    /**
     * @return array<string, mixed>
     */
    protected function paypalValues(): array
    {
        return PaypalSettings::load($this->settings());
    }
}
