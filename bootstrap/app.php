<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\ShopifyStandaloneAuth;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;



return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
        $middleware->alias([
            'shopify.standalone' => ShopifyStandaloneAuth::class,
        ]);
        // Authenticate before route models are loaded, so that guests cannot
        // tell existing record IDs (401) from missing ones (404).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ShopifyStandaloneAuth::class,
        );
        $middleware->validateCsrfTokens(
            except: [
                '/webhooks/shopify',
                'webhooks/shopify/fulfillment_order_notification',
                '/webhooks/fullscript',
            ]
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
