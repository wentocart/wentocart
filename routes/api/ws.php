<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\WebserviceController;
use App\Http\Controllers\Api\V1\WebserviceExtendedController;
use App\Http\Controllers\Api\V1\WebserviceRedirectsController;
use App\Http\Controllers\Api\V1\WebserviceResourcesController;
    Route::prefix('ws')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [WebserviceController::class, 'index'])->middleware('webservice:shop.read');
        Route::get('/store', [WebserviceController::class, 'shop'])->middleware('webservice:shop.read');
        Route::get('/languages', [WebserviceResourcesController::class, 'languages'])->middleware('webservice:shop.read');
        Route::get('/currencies', [WebserviceResourcesController::class, 'currencies'])->middleware('webservice:shop.read');
        Route::get('/countries', [WebserviceResourcesController::class, 'countries'])->middleware('webservice:shop.read');
        Route::get('/countries/{country}', [WebserviceResourcesController::class, 'showCountry'])->middleware('webservice:shop.read');
        Route::get('/shipping-methods', [WebserviceResourcesController::class, 'shippingMethods'])->middleware('webservice:shop.read');
        Route::get('/cms-pages', [WebserviceResourcesController::class, 'cmsPages'])->middleware('webservice:shop.read');
        Route::get('/cms-pages/{page}', [WebserviceResourcesController::class, 'showCmsPage'])->middleware('webservice:shop.read');

        Route::get('/products', [WebserviceController::class, 'products'])->middleware('webservice:catalog.read');
        Route::post('/products', [WebserviceController::class, 'storeProduct'])->middleware('webservice:catalog.write');
        Route::get('/products/{product}', [WebserviceController::class, 'showProduct'])->middleware('webservice:catalog.read');
        Route::patch('/products/{product}', [WebserviceController::class, 'updateProduct'])->middleware('webservice:catalog.write');
        Route::delete('/products/{product}', [WebserviceController::class, 'destroyProduct'])->middleware('webservice:catalog.write');
        Route::get('/products/{product}/combinations', [WebserviceExtendedController::class, 'productCombinations'])->middleware('webservice:catalog.read');
        Route::put('/products/{product}/combinations', [WebserviceExtendedController::class, 'syncProductCombinations'])->middleware('webservice:catalog.write');
        Route::get('/products/{product}/images', [WebserviceExtendedController::class, 'productImages'])->middleware('webservice:catalog.read');
        Route::post('/products/{product}/images', [WebserviceExtendedController::class, 'attachProductImage'])->middleware('webservice:catalog.write');
        Route::delete('/products/{product}/images/{image}', [WebserviceExtendedController::class, 'deleteProductImage'])->middleware('webservice:catalog.write');
        Route::get('/products/{product}/group-prices', [WebserviceExtendedController::class, 'productGroupPrices'])->middleware('webservice:catalog.read');
        Route::put('/products/{product}/group-prices', [WebserviceExtendedController::class, 'syncProductGroupPrices'])->middleware('webservice:catalog.write');
        Route::get('/stock', [WebserviceResourcesController::class, 'stock'])->middleware('webservice:catalog.read');
        Route::patch('/stock', [WebserviceExtendedController::class, 'updateStock'])->middleware('webservice:catalog.write');
        Route::get('/warehouses', [WebserviceExtendedController::class, 'warehouses'])->middleware('webservice:catalog.read');
        Route::get('/categories', [WebserviceResourcesController::class, 'categories'])->middleware('webservice:catalog.read');
        Route::post('/categories', [WebserviceExtendedController::class, 'storeCategory'])->middleware('webservice:catalog.write');
        Route::get('/categories/{category}', [WebserviceResourcesController::class, 'showCategory'])->middleware('webservice:catalog.read');
        Route::patch('/categories/{category}', [WebserviceExtendedController::class, 'updateCategory'])->middleware('webservice:catalog.write');
        Route::delete('/categories/{category}', [WebserviceExtendedController::class, 'destroyCategory'])->middleware('webservice:catalog.write');
        Route::get('/brands', [WebserviceResourcesController::class, 'brands'])->middleware('webservice:catalog.read');
        Route::post('/brands', [WebserviceExtendedController::class, 'storeBrand'])->middleware('webservice:catalog.write');
        Route::get('/brands/{brand}', [WebserviceResourcesController::class, 'showBrand'])->middleware('webservice:catalog.read');
        Route::patch('/brands/{brand}', [WebserviceExtendedController::class, 'updateBrand'])->middleware('webservice:catalog.write');
        Route::delete('/brands/{brand}', [WebserviceExtendedController::class, 'destroyBrand'])->middleware('webservice:catalog.write');
        Route::get('/tags', [WebserviceResourcesController::class, 'tags'])->middleware('webservice:catalog.read');
        Route::post('/tags', [WebserviceExtendedController::class, 'storeTag'])->middleware('webservice:catalog.write');
        Route::get('/tags/{tag}', [WebserviceResourcesController::class, 'showTag'])->middleware('webservice:catalog.read');
        Route::delete('/tags/{tag}', [WebserviceExtendedController::class, 'destroyTag'])->middleware('webservice:catalog.write');
        Route::get('/redirects', [WebserviceRedirectsController::class, 'index'])->middleware('webservice:catalog.read');
        Route::post('/redirects', [WebserviceRedirectsController::class, 'store'])->middleware('webservice:catalog.write');
        Route::delete('/redirects/{redirect}', [WebserviceRedirectsController::class, 'destroy'])->middleware('webservice:catalog.write')->whereNumber('redirect');
        Route::get('/suppliers', [WebserviceResourcesController::class, 'suppliers'])->middleware('webservice:catalog.read');
        Route::post('/suppliers', [WebserviceExtendedController::class, 'storeSupplier'])->middleware('webservice:catalog.write');
        Route::get('/suppliers/{supplier}', [WebserviceResourcesController::class, 'showSupplier'])->middleware('webservice:catalog.read');
        Route::patch('/suppliers/{supplier}', [WebserviceExtendedController::class, 'updateSupplier'])->middleware('webservice:catalog.write');
        Route::delete('/suppliers/{supplier}', [WebserviceExtendedController::class, 'destroySupplier'])->middleware('webservice:catalog.write');
        Route::get('/features', [WebserviceResourcesController::class, 'features'])->middleware('webservice:catalog.read');
        Route::get('/features/{feature}', [WebserviceResourcesController::class, 'showFeature'])->middleware('webservice:catalog.read');
        Route::get('/reviews', [WebserviceExtendedController::class, 'reviews'])->middleware('webservice:catalog.read');
        Route::patch('/reviews/{review}', [WebserviceExtendedController::class, 'updateReview'])->middleware('webservice:catalog.write');

        Route::get('/orders', [WebserviceController::class, 'orders'])->middleware('webservice:orders.read');
        Route::post('/orders', [WebserviceExtendedController::class, 'storeOrder'])->middleware('webservice:orders.write');
        Route::get('/orders/{order}', [WebserviceController::class, 'showOrder'])->middleware('webservice:orders.read');
        Route::patch('/orders/{order}/status', [WebserviceController::class, 'updateOrderStatus'])->middleware('webservice:orders.write');
        Route::get('/orders/{order}/shipments', [WebserviceExtendedController::class, 'orderShipments'])->middleware('webservice:orders.read');
        Route::post('/orders/{order}/shipments', [WebserviceExtendedController::class, 'storeShipment'])->middleware('webservice:orders.write');
        Route::post('/orders/{order}/refund', [WebserviceExtendedController::class, 'refundOrder'])->middleware('webservice:orders.write');
        Route::post('/orders/{order}/notes', [WebserviceExtendedController::class, 'storeOrderNote'])->middleware('webservice:orders.write');
        Route::get('/order-stages', [WebserviceExtendedController::class, 'orderStages'])->middleware('webservice:orders.read');
        Route::get('/returns', [WebserviceExtendedController::class, 'returns'])->middleware('webservice:orders.read');

        Route::get('/customers', [WebserviceController::class, 'customers'])->middleware('webservice:customers.read');
        Route::post('/customers', [WebserviceController::class, 'storeCustomer'])->middleware('webservice:customers.write');
        Route::get('/customers/{customer}/addresses', [WebserviceResourcesController::class, 'customerAddresses'])->middleware('webservice:customers.read');
        Route::get('/customers/{customer}', [WebserviceController::class, 'showCustomer'])->middleware('webservice:customers.read');
        Route::patch('/customers/{customer}', [WebserviceController::class, 'updateCustomer'])->middleware('webservice:customers.write');
        Route::delete('/customers/{customer}', [WebserviceExtendedController::class, 'destroyCustomer'])->middleware('webservice:customers.write');
        Route::get('/addresses', [WebserviceResourcesController::class, 'addresses'])->middleware('webservice:customers.read');
        Route::post('/addresses', [WebserviceExtendedController::class, 'storeAddress'])->middleware('webservice:customers.write');
        Route::get('/addresses/{address}', [WebserviceResourcesController::class, 'showAddress'])->middleware('webservice:customers.read');
        Route::patch('/addresses/{address}', [WebserviceExtendedController::class, 'updateAddress'])->middleware('webservice:customers.write');
        Route::delete('/addresses/{address}', [WebserviceExtendedController::class, 'destroyAddress'])->middleware('webservice:customers.write');
        Route::get('/customer-groups', [WebserviceResourcesController::class, 'customerGroups'])->middleware('webservice:customers.read');
        Route::post('/customer-groups', [WebserviceExtendedController::class, 'storeCustomerGroup'])->middleware('webservice:customers.write');
        Route::patch('/customer-groups/{group}', [WebserviceExtendedController::class, 'updateCustomerGroup'])->middleware('webservice:customers.write');
        Route::delete('/customer-groups/{group}', [WebserviceExtendedController::class, 'destroyCustomerGroup'])->middleware('webservice:customers.write');

        Route::get('/coupons', [WebserviceExtendedController::class, 'coupons'])->middleware('webservice:promo.read');
        Route::post('/coupons', [WebserviceExtendedController::class, 'storeCoupon'])->middleware('webservice:promo.write');
        Route::delete('/coupons/{coupon}', [WebserviceExtendedController::class, 'destroyCoupon'])->middleware('webservice:promo.write');

        Route::get('/tax-classes', [WebserviceExtendedController::class, 'taxClasses'])->middleware('webservice:shop.read');
        Route::get('/tax-rules', [WebserviceExtendedController::class, 'taxRules'])->middleware('webservice:shop.read');
        Route::get('/payment-methods', [WebserviceExtendedController::class, 'paymentMethods'])->middleware('webservice:shop.read');

        Route::get('/sellers', [WebserviceExtendedController::class, 'sellers'])->middleware('webservice:marketplace.read');
        Route::patch('/sellers/{seller}/status', [WebserviceExtendedController::class, 'updateSellerStatus'])->middleware('webservice:marketplace.write');
        Route::get('/seller-orders', [WebserviceExtendedController::class, 'sellerOrders'])->middleware('webservice:marketplace.read');
        Route::get('/seller-payouts', [WebserviceExtendedController::class, 'sellerPayouts'])->middleware('webservice:marketplace.read');
        Route::post('/seller-payouts/{withdrawal}/process', [WebserviceExtendedController::class, 'processSellerPayout'])->middleware('webservice:marketplace.write');

        Route::get('/webhooks', [WebserviceController::class, 'webhooks'])->middleware('webservice:webhooks.manage');
        Route::post('/webhooks', [WebserviceController::class, 'storeWebhook'])->middleware('webservice:webhooks.manage');
        Route::delete('/webhooks/{webhook}', [WebserviceController::class, 'destroyWebhook'])->middleware('webservice:webhooks.manage');
    });
