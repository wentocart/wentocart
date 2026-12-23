<?php

use App\Http\Controllers\Api\ApiLandingController;
use Illuminate\Support\Facades\Route;

Route::get('/', ApiLandingController::class)->middleware('throttle:60,1');
Route::get('/json', ApiLandingController::class)->middleware('throttle:60,1');
// Wento API: unversioned aliases retired. Canonical surfaces live under /api/v1/store and /api/v1/console.

Route::prefix('v1')->group(function () {
    require __DIR__.'/api/graphql.php';
    require __DIR__.'/api/console.php';
    require __DIR__.'/api/store.php';
    require __DIR__.'/api/seller.php';
    require __DIR__.'/api/store-extra.php';
    require __DIR__.'/api/auth.php';
    require __DIR__.'/api/store-checkout.php';
    require __DIR__.'/api/payments.php';
    require __DIR__.'/api/ws.php';
    require __DIR__.'/api/customer.php';

    Route::post('/oauth/token', [\App\Http\Controllers\Api\V1\OAuth2Controller::class, 'token'])->middleware('throttle:30,1');
    Route::post('/oauth/introspect', [\App\Http\Controllers\Api\V1\OAuth2Controller::class, 'introspect'])->middleware('throttle:60,1');
    Route::post('/oauth/revoke', [\App\Http\Controllers\Api\V1\OAuth2Controller::class, 'revoke'])->middleware('throttle:30,1');

    // Extension distribution (a shop that publishes extensions to other shops; off by default).
    Route::get('/extensions/catalog', [\App\Http\Controllers\Api\V1\ExtensionDistributionController::class, 'catalog'])->middleware('throttle:60,1');
    Route::get('/extensions/versions', [\App\Http\Controllers\Api\V1\ExtensionDistributionController::class, 'versions'])->middleware('throttle:60,1');
    Route::get('/extensions/{vendor}/{name}/download', [\App\Http\Controllers\Api\V1\ExtensionDistributionController::class, 'download'])
        ->where(['vendor' => '[a-z0-9][a-z0-9-]{0,63}', 'name' => '[a-z0-9][a-z0-9-]{0,63}'])
        ->middleware('throttle:20,1');
});
