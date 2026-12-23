<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Api\OpenApi\PlaygroundStorefrontKey;
use App\Domain\Api\OpenApi\ShopOpenApiDocument;
use App\Http\Controllers\Controller;
use App\Support\ApiPlayground;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShopOpenApiController extends Controller
{
    public function docs(Request $request): JsonResponse|Response
    {
        $base = rtrim(url('/'), '/'); // keeps the shop folder (subfolder installs)
        if (ApiPlayground::wantsReferencePage($request)) {
            $title = e((string) config('wento.name', 'WentoCart')).' Shop API';

            return response(ApiPlayground::reference(
                $title,
                $base.'/api/v1/store/docs?format=json',
                $base.'/api/v1/store/playground',
                'The storefront endpoints under <code>/api/v1/store</code> (catalog, cart, checkout, customer account). Read only: nothing can be sent from this page.',
            ), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Vary' => 'Accept']);
        }

        return response()->json(ShopOpenApiDocument::build($base))->header('Vary', 'Accept');
    }

    public function playground(Request $request): Response
    {
        $base = rtrim(url('/'), '/'); // keeps the shop folder (subfolder installs)
        $specUrl = $base.'/api/v1/store/docs?format=json';
        $title = e((string) config('wento.name', 'WentoCart')).' Shop API';

        $injectKey = PlaygroundStorefrontKey::injectKey();
        $autoOn = $injectKey !== '';
        $modeNote = $autoOn
            ? 'Auto-inject <strong>ON</strong> — <code>X-STOREFRONT-KEY</code> is sent from <code>STOREFRONT_PLAYGROUND_KEY</code> (local/private only).'
            : 'Auto-inject <strong>OFF</strong> — paste <code>X-STOREFRONT-KEY</code> per operation, or set <code>API_PLAYGROUND_AUTO_INJECT_STOREFRONT_KEY=true</code>.';

        $html = ApiPlayground::html($title, $specUrl,
            '<strong>'.$title.'</strong> — Swagger playground. Reference: <a href="'.e($base.'/api/v1/store/docs').'">/api/v1/store/docs</a>. '
            .'Authorize with a customer Bearer from <code>POST /shop/customer/login</code>. '.$modeNote,
            $injectKey);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
