<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Api\OpenApi\AdminOpenApiDocument;
use App\Http\Controllers\Controller;
use App\Support\ApiPlayground;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdminOpenApiController extends Controller
{
    public function docs(Request $request): JsonResponse|Response
    {
        $base = rtrim(url('/'), '/'); // keeps the shop folder (subfolder installs)
        if (ApiPlayground::wantsReferencePage($request)) {
            $title = e((string) config('wento.name', 'WentoCart')).' Admin API';

            return response(ApiPlayground::reference(
                $title,
                $base.'/api/v1/console/docs?format=json',
                $base.'/api/v1/console/playground',
                'Every admin endpoint under <code>/api/v1/console</code>. Each call needs an Admin API token (<code>Authorization: Bearer id|token</code>) from Webhooks &amp; web services → Admin API. Read only: nothing can be sent from this page.',
            ), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Vary' => 'Accept']);
        }

        return response()->json(AdminOpenApiDocument::build($base))->header('Vary', 'Accept');
    }

    public function playground(Request $request): Response
    {
        $base = rtrim(url('/'), '/'); // keeps the shop folder (subfolder installs)
        $specUrl = $base.'/api/v1/console/docs?format=json';
        $title = e((string) config('wento.name', 'WentoCart')).' Admin API';

        $html = ApiPlayground::html($title, $specUrl,
            '<strong>'.$title.'</strong> — Swagger playground. Reference: <a href="'.e($base.'/api/v1/console/docs').'">/api/v1/console/docs</a>. '
            .'Click <strong>Authorize</strong> and paste an Admin API token (<code>id|token</code>) from Webhooks &amp; web services → Admin API.');

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
