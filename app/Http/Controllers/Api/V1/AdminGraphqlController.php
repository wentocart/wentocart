<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Api\Graphql\AdminGraphqlFieldPermissions;
use App\Domain\Api\Graphql\AdminSchema;
use App\Domain\Api\Graphql\GraphqlSecurityRules;
use App\Domain\Api\Graphql\GraphqlTiming;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\SyntaxError;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AdminGraphqlController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $started = GraphqlTiming::start();

        // Prefer Auth::guard — Request::user('admin') may not see Bearer-bound users.
        // Integration Bearer bind + rate-limit headers run in route middleware.
        if (! Auth::guard('admin')->user()) {
            if ($request->bearerToken()) {
                return GraphqlTiming::withHeaders(response()->json([
                    'message' => 'Unauthenticated.',
                    'error' => 'unauthenticated',
                ], 401), $started);
            }

            return GraphqlTiming::withHeaders(response()->json(['errors' => [['message' => 'Unauthenticated.']]], 401), $started);
        }

        if ($batchError = GraphqlSecurityRules::assertNotBatched($request)) {
            return GraphqlTiming::withHeaders(response()->json(['errors' => [['message' => $batchError]]], 400), $started);
        }

        $query = (string) $request->input('query', '');
        if ($query === '' && $request->isJson()) {
            $query = (string) $request->json('query', '');
        }
        if ($query === '') {
            return GraphqlTiming::withHeaders(response()->json(['errors' => [['message' => 'GraphQL query is required.']]], 400), $started);
        }
        if ($sizeError = GraphqlSecurityRules::assertQuerySize($query)) {
            return GraphqlTiming::withHeaders(response()->json(['errors' => [['message' => $sizeError]]], 400), $started);
        }
        if ($methodError = GraphqlSecurityRules::assertNoMutationOverGet($request, $query)) {
            return GraphqlTiming::withHeaders(response()->json(['errors' => [['message' => $methodError]]], 405)
                ->header('Allow', 'POST'), $started);
        }

        $variables = $request->input('variables', $request->json('variables'));
        if (! is_array($variables)) {
            $variables = null;
        }
        $operation = $request->input('operationName', $request->json('operationName'));
        $opName = is_string($operation) ? $operation : null;

        try {
            // Security: every root field needs the same permission as its admin screen.
            try {
                $document = Parser::parse($query);
            } catch (SyntaxError) {
                // Let the executor report the syntax error in the usual GraphQL shape.
                $document = $query;
            }
            $admin = Auth::guard('admin')->user();
            if ($admin instanceof Admin && ! is_string($document)
                && ($denied = AdminGraphqlFieldPermissions::firstDenied($admin, $document, $opName)) !== null) {
                return GraphqlTiming::withHeaders(response()->json([
                    'errors' => [[
                        'message' => 'You do not have permission to perform this action.',
                        'path' => [$denied],
                        'extensions' => ['code' => 'FORBIDDEN'],
                    ]],
                    'data' => null,
                ], 403), $started, $opName);
            }

            $result = GraphQL::executeQuery(
                AdminSchema::build(),
                $document,
                null,
                null,
                $variables,
                $opName,
                null,
                GraphqlSecurityRules::rules(),
            );
            $flags = config('app.debug')
                ? (DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE)
                : DebugFlag::NONE;

            return GraphqlTiming::withHeaders(response()->json($result->toArray($flags)), $started, $opName);
        } catch (Throwable $e) {
            return GraphqlTiming::withHeaders(response()->json([
                'errors' => [['message' => config('app.debug') ? $e->getMessage() : 'GraphQL execution failed.']],
            ], 500), $started, $opName);
        }
    }
}
