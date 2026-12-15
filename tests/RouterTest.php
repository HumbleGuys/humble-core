<?php

declare(strict_types=1);

use HumbleCore\Routing\Route;
use HumbleCore\Routing\Router;
use Illuminate\Http\Response;
use Tests\Support\WordPressRoutingFunctions;

require_once __DIR__.'/Support/WordPressRoutingFunctions.php';

beforeEach(function (): void {
    $this->bootApplication();
    WordPressRoutingFunctions::reset();

    $GLOBALS['wp_query'] = new class
    {
        public bool $is_404 = false;

        public function set_404(): void
        {
            $this->is_404 = true;
        }
    };
});

afterEach(function (): void {
    unset($GLOBALS['wp_query']);
});

it('falls back to the registered 404 route with WordPress state and headers set before the controller runs', function (): void {
    $route = routerTestRoute('404', function (): string {
        expect($GLOBALS['wp_query']->is_404)->toBeTrue()
            ->and(WordPressRoutingFunctions::$statusCodes)->toBe([404])
            ->and(WordPressRoutingFunctions::$noCacheHeadersSent)->toBeTrue();

        return 'Custom not-found page';
    });
    $router = new TestWordPressRouter([$route]);

    $response = $router->initWp('unused-template.php');

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('Custom not-found page')
        ->and($router->getCurrentRoute())->toBe($route);
});

it('resolves a matching route without triggering the fallback', function (): void {
    $page = routerTestRoute('page', fn (): string => 'Page content', matches: true);
    $notFound = routerTestRoute('404', function (): never {
        throw new RuntimeException('The fallback should not run');
    });
    $router = new TestWordPressRouter([$page, $notFound]);

    expect($router->initWp('unused-template.php')->getContent())->toBe('Page content')
        ->and($router->getCurrentRoute())->toBe($page)
        ->and($GLOBALS['wp_query']->is_404)->toBeFalse()
        ->and(WordPressRoutingFunctions::$statusCodes)->toBeEmpty()
        ->and(WordPressRoutingFunctions::$noCacheHeadersSent)->toBeFalse();
});

it('returns a generic 404 when no WordPress 404 route is registered', function (): void {
    $apiRoute = new Route('GET', '404', function (): never {
        throw new RuntimeException('An HTTP route must not be used as the WordPress fallback');
    });
    $router = new TestWordPressRouter([$apiRoute]);

    $response = $router->initWp('unused-template.php');

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('Not Found')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($router->getCurrentRoute())->toBeNull()
        ->and($GLOBALS['wp_query']->is_404)->toBeTrue();
});

it('propagates controller failures instead of treating them as missing routes', function (bool $matches): void {
    $exception = new RuntimeException('Controller failed');
    $route = routerTestRoute($matches ? 'page' : '404', function () use ($exception): never {
        throw $exception;
    }, $matches);
    $router = new TestWordPressRouter([$route]);

    expect(fn () => $router->initWp('unused-template.php'))->toThrow($exception);
})->with([
    'matching route' => [true],
    '404 fallback' => [false],
]);

it('propagates invalid fallback handlers as configuration errors', function (): void {
    $router = new TestWordPressRouter([routerTestRoute('404', new stdClass)]);

    $router->initWp('unused-template.php');
})->throws(UnexpectedValueException::class, 'Invalid route action for: [404].');

it('passes normalized WordPress responses back through the middleware', function (): void {
    $route = routerTestRoute('page', fn () => 'Rendered', matches: true);
    $route->middleware(function ($request, Closure $next): Response {
        $response = $next($request);
        $response->headers->set('X-Rendered', $response->getContent());

        return $response;
    });

    $response = (new TestWordPressRouter([$route]))->initWp('unused-template.php');

    expect($response->headers->get('X-Rendered'))->toBe('Rendered')
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('nests middleware in registration order and scopes it to its group', function (): void {
    $router = new Router;
    $events = [];
    $trace = function (string $name) use (&$events): Closure {
        return function ($request, Closure $next) use (&$events, $name): Response {
            $events[] = $name;
            $response = $next($request);
            $events[] = $response->getContent().$name;

            return $response;
        };
    };
    $router->group($trace('outer'), function () use ($router, $trace): void {
        $router->group($trace('inner'), function () use ($router, $trace): void {
            $router->get('item', fn () => ['id' => 1])->middleware($trace('route'));
        });
    });
    $other = $router->get('other', fn () => 'Other');

    $response = $router->respond($router->getRoutes()[0], []);
    $router->respond($other, []);

    expect($events)->toBe(['outer', 'inner', 'route', '{"id":1}route', '{"id":1}inner', '{"id":1}outer'])
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($response->headers->get('Cache-Control'))->toBe('no-cache, private');
});

it('allows middleware to refuse a request before the action runs', function (): void {
    $router = new Router;
    $route = $router->post('items', fn () => throw new LogicException)
        ->middleware(fn () => response('Forbidden', 403));

    expect($router->respond($route, [])->getStatusCode())->toBe(403);
});

it('only adds wildcard CORS to API routes that opt in', function (): void {
    $router = new Router;
    $route = $router->get('items', fn () => ['id' => 1]);
    $route->api = true;

    expect($router->respond($route, [])->headers->has('Access-Control-Allow-Origin'))->toBeFalse();

    $route->allowCrossOrigin();
    expect($router->respond($route, [])->headers->get('Access-Control-Allow-Origin'))->toBe('*');

    $route->handler = fn () => response('OK', 200, ['Access-Control-Allow-Origin' => 'https://contest.example']);
    expect($router->respond($route, [])->headers->get('Access-Control-Allow-Origin'))->toBe('https://contest.example');
});

function routerTestRoute(string $path, mixed $handler, bool $matches = false): Route
{
    $route = test()->getMockBuilder(Route::class)
        ->setConstructorArgs(['WP', $path, $handler])
        ->onlyMethods(['isMatching', 'getWpIdForRoute'])
        ->getMock();
    $route->method('isMatching')->willReturn($matches);
    $route->method('getWpIdForRoute')->willReturn(null);

    return $route;
}

final class TestWordPressRouter extends Router
{
    /** @param list<Route> $routes */
    public function __construct(array $routes)
    {
        $this->routes = $routes;
    }
}
