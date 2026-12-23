<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Catalog\Services\UrlResolver;
use App\Domain\Plugin\PageDocument;
use App\Domain\Plugin\PluginKernel;
use App\Domain\Plugin\Support\ModuleBuses;
use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use App\Http\Controllers\Controller;
use App\Support\WebBase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Hosts storefront pages declared by extensions via $this->pages()->front($page, $class, $auth).
 */
class ModuleFrontController extends Controller
{
    public function __invoke(Request $request, PluginKernel $kernel, string $vendor, string $name, string $page = 'index'): SymfonyResponse
    {
        $kernel->boot();

        $vendor = preg_replace('/[^a-z0-9-]/', '', strtolower($vendor)) ?? '';
        $name = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?? '';
        $page = preg_replace('/[^a-z0-9-]/', '', strtolower($page ?: 'index')) ?? 'index';

        if (! $kernel->extensionActive($vendor.'/'.$name)) {
            abort(404);
        }

        $entry = ModuleBuses::findFrontPage($vendor, $name, $page);
        if (! $entry) {
            abort(404);
        }

        if (! empty($entry['auth']) && ! auth('customer')->check()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Authentication required.'], 401);
            }

            return redirect(WebBase::url('/login'));
        }

        $plugin = $kernel->instance($vendor, $name);
        if (! $plugin) {
            abort(404);
        }

        $class = $entry['class'] ?? '';
        if (! is_string($class) || ! class_exists($class)) {
            abort(404);
        }

        $ctx = $plugin->context();
        $modReq = ModuleRequest::capture($request->method(), $request->all());

        if (is_subclass_of($class, ModuleController::class)) {
            $controller = new $class($ctx);

            if ($request->isMethod('POST') && method_exists($controller, 'storeResponse')) {
                $response = $controller->storeResponse($modReq);
                if ($response instanceof SymfonyResponse) {
                    return $response;
                }
            }

            if ($request->isMethod('GET') && method_exists($controller, 'indexResponse')) {
                $response = $controller->indexResponse($modReq);
                if ($response instanceof SymfonyResponse) {
                    return $response;
                }
            }

            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                return app(StorefrontController::class)($request, app(UrlResolver::class));
            }

            $method = $request->isMethod('GET') ? 'index' : 'store';
            $result = PageDocument::sanitize($controller->{$method}($modReq));

            return new JsonResponse($result);
        }

        $controller = new $class();
        if (method_exists($controller, 'setContext')) {
            $controller->setContext($ctx);
        }

        $method = $request->isMethod('POST') && method_exists($controller, 'store')
            ? 'store'
            : (method_exists($controller, 'show') ? 'show' : 'handle');

        if (! method_exists($controller, $method)) {
            abort(404);
        }

        $result = $controller->{$method}($modReq, $ctx);
        if ($result instanceof SymfonyResponse) {
            return $result;
        }
        if (is_array($result)) {
            return new JsonResponse($result);
        }

        return new Response((string) $result, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
