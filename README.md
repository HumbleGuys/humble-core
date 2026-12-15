humble-core

## Route middleware

Register middleware on a route or wrap several routes in a group.

```php
Route::group(MeasureRequest::class, function (): void {
    Route::wp('page', PageController::class);
    Route::post('settings', UpdateSettings::class)->middleware(SameOriginOnly::class);
});
```

Illuminate resolves middleware classes from the container. Instances and closures
also work. The first middleware runs outermost. Its `handle(Request $request,
Closure $next): Response` method receives an Illuminate request and can return
early or call `$next($request)` to get a Symfony response. Views are rendered
inside the pipeline. Exceptions reach the server error handler after unwinding.

GET routes also handle HEAD. WordPress renders HEAD through `template_include`
so middleware sees the same status and headers. Symfony removes the body before
sending the response.

## Upgrading from 0.2.3

- `Router::initWp()` and `WordPressRouteResultHandler::toResponse()` return
  responses. The latter replaces `WordPressRouteResultHandler::send()`.
- New responses use Symfony's default `no-cache, private`. Opt in to public
  caching in the application.
- For API routes that accept cross-origin requests, explicitly chain
  `->allowCrossOrigin()` to enable wildcard CORS and OPTIONS preflight.
  An explicit response origin is preserved.

## WordPress 404 routes

Register a custom not-found page using `Route::wp('404', $handler)`. When no
WordPress route matches, the router sets the main query to 404, sends the 404
status and no-cache headers, and resolves this registered route. If no 404 route
is registered, it returns a plain `Not Found` response with status 404.

Controller and rendering exceptions still go through the server-error handler.

## Server errors

An unexpected exception in a WordPress route or a GET, POST, PUT or DELETE route
is logged and passed to the handler from `Router::setServerErrorHandler`. The
handler gets the failed route, or `null` when no WordPress route matched, from
`getCurrentRoute()`:

```php
$router->setServerErrorHandler(function (Throwable $e) use ($router): ?Response {
    \Sentry\captureException($e);

    return $router->getCurrentRoute()?->isApi() ? null : response(view('500'), 500);
});
```

The handler's response is sent when it returns one. Otherwise API routes, the
ones loaded with `loadApiRoutesFrom`, answer with status 500 and
`{"message":"server_error"}`, and other routes with a plain `500 error`, both
with `Cache-Control: no-cache`. In the local environment the exception is
rethrown so the debug page shows it.

Responses a route returns, such as a 404 or a 422, are sent as they are.
