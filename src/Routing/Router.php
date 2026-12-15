<?php

namespace HumbleCore\Routing;

use Closure;
use HumbleCore\Support\Facades\Action;
use Illuminate\Http\JsonResponse;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class Router
{
    protected array $routes = [];

    /** @var list<string|object> */
    private array $groupMiddleware = [];

    protected string $pathPrefix = '';

    protected ?Route $currentRoute = null;

    public $serverErrorHandler;

    public $underConstructionHandler;

    public function get(string $path, $handler): Route
    {
        return $this->addRoute('GET', $this->addPathPrefix($path), $handler);
    }

    public function post(string $path, $handler): Route
    {
        return $this->addRoute('POST', $this->addPathPrefix($path), $handler);
    }

    public function put(string $path, $handler): Route
    {
        return $this->addRoute('PUT', $this->addPathPrefix($path), $handler);
    }

    public function delete(string $path, $handler): Route
    {
        return $this->addRoute('DELETE', $this->addPathPrefix($path), $handler);
    }

    public function wp(string $path, $handler): Route
    {
        return $this->addRoute('WP', $path, $handler);
    }

    public function group(string|object $middleware, Closure $routes): void
    {
        $this->groupMiddleware[] = $middleware;

        try {
            $routes();
        } finally {
            array_pop($this->groupMiddleware);
        }
    }

    public function addRoute($verb, $path, $handler, $name = null)
    {
        $route = new Route($verb, $path, $handler, $name);
        $route->middleware(...$this->groupMiddleware);
        $route->api = $verb !== 'WP' && $this->pathPrefix === '/api';

        $this->routes[] = $route;

        return $route;
    }

    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function getRoute(string $name): Route
    {
        return collect($this->routes)->firstWhere('name', $name);
    }

    public function getCurrentRoute(): ?Route
    {
        return $this->currentRoute;
    }

    public function loadRoutesFrom($path)
    {
        include $path;
    }

    public function loadApiRoutesFrom($path)
    {
        $this->pathPrefix = '/api';

        include $path;

        $this->pathPrefix = '';
    }

    public function resolveRoute(): void
    {
        $routes = collect($this->routes)->filter(fn (Route $r) => $r->verb !== 'WP');

        $route = $routes->first(fn (Route $r) => $r->isMatching());

        if ($route) {
            $this->currentRoute = $route;

            $arguments = $route->parameters();

            Action::add('wp_loaded', function () use ($route, $arguments) {
                $this->respond($route, $arguments)->prepare(request())->send();
                exit();
            });

            return;
        }

        $preflight = $this->preflightResponse();

        if ($preflight !== null) {
            $preflight->send();
            exit();
        }
    }

    /**
     * The response of a GET, POST, PUT or DELETE route, or the server-error
     * response if the route fails unexpectedly.
     *
     * @param  list<string>  $arguments
     */
    public function respond(Route $route, array $arguments): Response
    {
        $this->currentRoute = $route;

        try {
            $response = $this->dispatch($route, fn () => app(ApiRouteResultHandler::class)
                ->toResponse($route->resolve($arguments)));
        } catch (Throwable $e) {
            $response = $this->serverErrorResponse($e);
        }

        if ($route->allowsCrossOrigin() && ! $response->headers->has('Access-Control-Allow-Origin')) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
        }

        return $response;
    }

    private function dispatch(Route $route, Closure $destination): Response
    {
        return (new Pipeline(app()))
            ->send(request())
            ->through($route->middlewareList())
            ->then($destination);
    }

    /**
     * Logs an unexpected error and passes it to the server-error handler, which
     * can tell the failed route from getCurrentRoute(). The handler's response
     * is used when it returns one; otherwise API routes answer with a generic
     * JSON error and other routes with a plain one. Local environments rethrow
     * the error.
     */
    public function serverErrorResponse(Throwable $e): Response
    {
        if (app()->isLocal()) {
            throw $e;
        }

        logger()->error($e->getMessage());

        if (! empty($this->serverErrorHandler)) {
            $response = call_user_func($this->serverErrorHandler, $e);

            if ($response instanceof Response) {
                return $response;
            }
        }

        if ($this->currentRoute?->isApi()) {
            return new JsonResponse(['message' => 'server_error'], 500, [
                'Cache-Control' => 'no-cache',
            ]);
        }

        return response('500 error', 500, ['Cache-Control' => 'no-cache']);
    }

    public function preflightResponse(): ?Response
    {
        if (request()->getRealMethod() !== 'OPTIONS') {
            return null;
        }

        // Match before checking CORS so a private route shadows a later wildcard.
        $matchingRoutes = collect($this->routes)
            ->filter(fn (Route $route) => $route->verb !== 'WP' && $route->isMatchingPath())
            ->unique('verb')
            ->filter(fn (Route $route) => $route->allowsCrossOrigin());

        if ($matchingRoutes->isEmpty()) {
            return null;
        }

        $allowedMethods = $matchingRoutes
            ->pluck('verb')
            ->when($matchingRoutes->contains('verb', 'GET'), fn ($methods) => $methods->push('HEAD'))
            ->push('OPTIONS')
            ->join(', ');

        $requestedHeaders = trim(request()->server('HTTP_ACCESS_CONTROL_REQUEST_HEADERS') ?? '') ?: 'Content-Type';

        return response(status: 204, headers: [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => $allowedMethods,
            'Access-Control-Allow-Headers' => $requestedHeaders,
            'Access-Control-Max-Age' => '86400',
        ]);
    }

    public function initWp($template): Response
    {
        $routes = collect($this->routes)->filter(fn (Route $route) => $route->verb === 'WP');
        $route = $routes->first(fn (Route $route) => $route->isMatching());

        if (! $route) {
            global $wp_query;

            $wp_query->set_404();
            status_header(404);
            nocache_headers();

            $route = $routes->firstWhere('path', '404');
        }

        $this->currentRoute = $route;

        if ($route) {
            return $this->dispatch($route, fn () => app(WordPressRouteResultHandler::class)
                ->toResponse($route->resolveWpRoute(), is_404() ? 404 : 200));
        }

        return response('Not Found', 404, ['Cache-Control' => 'no-cache']);
    }

    public function setServerErrorHandler(callable $handler)
    {
        $this->serverErrorHandler = $handler;
    }

    public function setUnderConstructionHandler(callable $handler)
    {
        $this->underConstructionHandler = $handler;
    }

    protected function addPathPrefix(string $path): string
    {
        return "{$this->pathPrefix}/{$path}";
    }
}
