<?php

declare(strict_types=1);

use HumbleCore\Routing\Route;
use HumbleCore\Routing\Router;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Monolog\Handler\NullHandler;

beforeEach(function (): void {
    $this->bootApplication(config: [
        'logging' => [
            'default' => 'null',
            'channels' => [
                'null' => ['driver' => 'monolog', 'handler' => NullHandler::class],
            ],
        ],
    ]);
});

afterEach(function (): void {
    $_ENV['APP_ENV'] = 'testing';
});

it('answers an unexpected page route error with the response of the server-error handler', function (): void {
    $exception = new RuntimeException('Controller failed');
    $route = routeServerErrorRoute(fn (): never => throw $exception);
    $router = new Router;
    $calls = [];
    $router->setServerErrorHandler(function (Throwable $e) use ($router, &$calls): Response {
        $calls[] = [$e, $router->getCurrentRoute()];

        return new Response('Error page', 500, ['Cache-Control' => 'no-cache']);
    });

    $response = $router->respond($route, ['42']);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe('Error page')
        ->and($calls)->toBe([[$exception, $route]]);
});

it('answers an unexpected API route error with a generic JSON 500 when the handler returns nothing', function (string $verb): void {
    $exception = new RuntimeException('Secret details');
    $route = routeServerErrorRoute(fn (): never => throw $exception, api: true, verb: $verb)->allowCrossOrigin();
    $router = new Router;
    $calls = [];
    $router->setServerErrorHandler(function (Throwable $e) use ($router, &$calls): void {
        $calls[] = [$e, $router->getCurrentRoute()];
    });

    $response = $router->respond($route, []);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe('{"message":"server_error"}')
        ->and($response->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($calls)->toBe([[$exception, $route]]);
})->with(['GET', 'POST']);

it('answers with the default 500 without a server-error handler', function (bool $api, string $content): void {
    $route = routeServerErrorRoute(fn (): never => throw new RuntimeException('Failed'), $api);

    $response = (new Router)->respond($route, []);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe($content)
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache');
})->with([
    'page route' => [false, '500 error'],
    'API route' => [true, '{"message":"server_error"}'],
]);

it('calls the server-error handler with only the exception', function (): void {
    $exception = new RuntimeException('Failed');
    $route = routeServerErrorRoute(fn (): never => throw $exception);
    $router = new Router;
    $reported = [];
    // Like Sentry\captureException, whose optional second parameter is not a route.
    $router->setServerErrorHandler(function (Throwable $e, ?stdClass $hint = null) use (&$reported): void {
        $reported[] = [$e, $hint];
    });

    $response = $router->respond($route, []);

    expect($reported)->toBe([[$exception, null]])
        ->and($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe('500 error');
});

it('catches errors while a page route view renders', function (): void {
    $exception = new RuntimeException('Render failed');
    $route = routeServerErrorRoute(fn (): Renderable => new class($exception) implements Renderable
    {
        public function __construct(private Throwable $exception) {}

        public function render(): string
        {
            throw $this->exception;
        }
    });
    $router = new Router;
    $reported = [];
    $router->setServerErrorHandler(function (Throwable $e) use (&$reported): void {
        $reported[] = $e;
    });

    $response = $router->respond($route, []);

    expect($reported)->toBe([$exception])
        ->and($response->getStatusCode())->toBe(500);
});

it('rethrows unexpected route errors locally for debugging', function (bool $api): void {
    $_ENV['APP_ENV'] = 'local';
    $exception = new RuntimeException('Failed');
    $route = routeServerErrorRoute(fn (): never => throw $exception, $api);
    $router = new Router;
    $router->setServerErrorHandler(function (): never {
        throw new LogicException('The handler should not run locally');
    });

    expect(fn () => $router->respond($route, []))->toThrow($exception);
})->with([
    'page route' => [false],
    'API route' => [true],
]);

it('keeps intentional error responses from API routes', function (JsonResponse $intended): void {
    $route = routeServerErrorRoute(fn (): JsonResponse => $intended, api: true, verb: 'POST');
    $router = new Router;
    $router->setServerErrorHandler(function (): never {
        throw new LogicException('The handler should not run');
    });

    $response = $router->respond($route, []);

    expect($response)->toBe($intended)
        ->and($response->getStatusCode())->toBe($intended->getStatusCode())
        ->and($response->getContent())->toBe($intended->getContent());
})->with([
    'not found' => fn () => new JsonResponse(null, 404),
    'validation error' => fn () => new JsonResponse(['message' => 'validation_error'], 422),
]);

it('marks routes loaded from an API route file as API routes', function (): void {
    $router = new Router;
    $routes = tempnam(sys_get_temp_dir(), 'humble-core-routes-');
    file_put_contents($routes, <<<'PHP'
        <?php
        $this->get('items', fn () => 'Items');
        $this->post('items', fn () => 'Created');
        PHP);

    try {
        $router->loadRoutesFrom($routes);
        $router->loadApiRoutesFrom($routes);
    } finally {
        unlink($routes);
    }

    $router->wp('page', fn () => 'Page');

    expect(collect($router->getRoutes())->map(fn (Route $route): array => [$route->verb, $route->path, $route->isApi()])->all())
        ->toBe([
            ['GET', '/items', false],
            ['POST', '/items', false],
            ['GET', '/api/items', true],
            ['POST', '/api/items', true],
            ['WP', 'page', false],
        ]);
});

function routeServerErrorRoute(Closure $handler, bool $api = false, string $verb = 'GET'): Route
{
    $route = new Route($verb, $api ? '/api/items' : '/items', $handler);
    $route->api = $api;

    return $route;
}
