<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\Support\ExtensionRuntime;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public inbound webhook endpoint for extensions: /api/v1/extensions/{vendor}/{name}/webhooks/{key}.
 */
class ExtensionWebhookController extends Controller
{
    public function __invoke(Request $request, PluginKernel $kernel, string $vendor, string $name, string $key): Response
    {
        $vendor = strtolower($vendor);
        $name = strtolower($name);
        $key = strtolower($key);
        $body = (string) $request->getContent();
        abort_if(strlen($body) > 1048576, 413);

        $kernel->boot();
        abort_unless(ExtensionRuntime::isActive($vendor.'/'.$name), 404);
        $handler = ModuleBuses::findWebhook($vendor, $name, $key);
        abort_unless($handler !== null, 404);

        $headers = [];
        foreach ($request->headers->all() as $header => $values) {
            if (in_array($header, ['cookie', 'php-auth-pw'], true)) {
                continue;
            }
            $headers[$header] = implode(', ', $values);
        }
        $json = null;
        if ($body !== '' && str_contains((string) $request->header('Content-Type'), 'json')) {
            $decoded = json_decode($body, true);
            $json = is_array($decoded) ? $decoded : null;
        }

        try {
            $result = $handler([
                'method' => $request->method(),
                'body' => $body,
                'json' => $json,
                'headers' => $headers,
                'query' => $request->query(),
                'ip' => (string) $request->ip(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Webhook {$vendor}/{$name}:{$key} failed: ".$e->getMessage());

            return response()->json(['message' => 'Webhook handler failed.'], 500);
        }

        if ($result === null) {
            return response('', 200);
        }
        $status = 200;
        $out = $result;
        if (is_array($result) && (array_key_exists('status', $result) || array_key_exists('body', $result)) && count(array_diff(array_keys($result), ['status', 'body'])) === 0) {
            $status = (int) ($result['status'] ?? 200);
            $out = $result['body'] ?? null;
        }
        if (($status < 200 || $status > 299) && ($status < 400 || $status > 499)) {
            $status = 200;
        }
        if (is_string($out)) {
            // Plain text only (verification challenges): never HTML from an extension on the shop's domain.
            return response($out, $status, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
        }

        return response()->json(is_array($out) ? $out : [], $status);
    }
}
