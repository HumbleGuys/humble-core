<?php

namespace HumbleCore\Routing;

use Illuminate\Support\Str;
use LogicException;
use UnexpectedValueException;

class Route
{
    /** Registered from an API route file, under /api. */
    public bool $api = false;

    private bool $crossOrigin = false;

    /** @var list<string|object> */
    private array $middleware = [];

    public function __construct(
        public $verb,
        public $path,
        public $handler,
        public $name = null
    ) {}

    public function middleware(string|object ...$middleware): static
    {
        array_push($this->middleware, ...$middleware);

        return $this;
    }

    /** @return list<string|object> */
    public function middlewareList(): array
    {
        return $this->middleware;
    }

    public function allowCrossOrigin(): static
    {
        if (! $this->isApi()) {
            throw new LogicException("Only API routes may allow cross-origin requests: [{$this->path}].");
        }

        $this->crossOrigin = true;

        return $this;
    }

    public function allowsCrossOrigin(): bool
    {
        return $this->api && $this->crossOrigin;
    }

    public function isMatching()
    {
        if ($this->verb === 'WP') {
            return $this->isMatchingWpRoute();
        }

        return $this->isMatchingRoute();
    }

    public function isApi(): bool
    {
        return $this->api;
    }

    public function isMatchingPath(): bool
    {
        $route = str(request()->server('REQUEST_URI'))
            ->beforeLast('?')
            ->rtrim('/');

        $routePath = str($this->path)->explode('/')->map(function ($part) {
            return str($part)->startsWith('{') ? '*' : $part;
        })->join('/');

        return $route->is($routePath)
            && $route->substrCount('/') === str($routePath)->substrCount('/');
    }

    public function isMatchingMethod(): bool
    {
        $method = request()->getRealMethod();

        return $method === $this->verb || ($method === 'HEAD' && $this->verb === 'GET');
    }

    public function isMatchingRoute(): bool
    {
        return $this->isMatchingMethod() && $this->isMatchingPath();
    }

    public function isMatchingWpRoute()
    {
        if (Str::startsWith($this->path, 'template-') && is_page_template(Str::after($this->path, 'template-'))) {
            return true;
        }

        if (is_home() && ! is_front_page() && $this->path === 'archive-post') {
            return true;
        }

        if (is_singular() && Str::startsWith($this->path, 'single')) {
            return is_singular(Str::after($this->path, 'single-'));
        }

        if (is_post_type_archive() && Str::startsWith($this->path, 'archive')) {
            return is_post_type_archive(Str::after($this->path, 'archive-'));
        }

        if (is_tax() && Str::startsWith($this->path, 'taxonomy')) {
            return is_tax(Str::after($this->path, 'taxonomy-'));
        }

        $routeChecks = [
            '404' => fn () => is_404(),
            'search' => fn () => is_search(),
            'front-page' => fn () => is_front_page(),
            'page' => fn () => is_page() && ! is_page_template(),
        ];

        return isset($routeChecks[$this->path]) && $routeChecks[$this->path]();
    }

    public function getWpIdForRoute()
    {
        if (Str::startsWith($this->path, 'template-') && is_page_template(Str::after($this->path, 'template-'))) {
            return get_the_ID();
        }

        if (is_home() && ! is_front_page() && $this->path === 'archive-post') {
            return get_option('page_for_posts');
        }

        if (is_singular() && Str::startsWith($this->path, 'single')) {
            return get_the_ID();
        }

        if (is_post_type_archive() && Str::startsWith($this->path, 'archive')) {
            return app('postTypes')->getArchiveIdFromPostType(Str::after($this->path, 'archive-'));
        }

        if (is_tax() && Str::startsWith($this->path, 'taxonomy')) {
            return get_queried_object_id();
        }

        if (is_404() || is_search()) {
            return;
        }

        if (is_front_page() || is_page()) {
            return get_the_ID();
        }
    }

    public function resolveWpRoute()
    {
        $id = $this->getWpIdForRoute();

        return $this->resolve([$id]);
    }

    /** @return list<string> */
    public function parameters(): array
    {
        $requestPath = parse_url((string) request()->server('REQUEST_URI'), PHP_URL_PATH) ?? '';
        $requestParts = explode('/', trim($requestPath, '/'));
        $routeParts = explode('/', trim($this->path, '/'));
        $parameters = [];

        foreach ($routeParts as $index => $part) {
            if (str_starts_with($part, '{')) {
                $parameters[] = rawurldecode($requestParts[$index] ?? '');
            }
        }

        return $parameters;
    }

    public function resolve($arg = [])
    {
        if (is_callable($this->handler)) {
            return call_user_func($this->handler, ...$arg);
        }

        if (is_array($this->handler)) {
            [$class, $method] = $this->handler;

            return app($class)->{$method}(...$arg);
        }

        if (is_string($this->handler) && method_exists($this->handler, '__invoke')) {
            return app($this->handler)->__invoke(...$arg);
        }

        throw new UnexpectedValueException("Invalid route action for: [{$this->path}].");
    }

    public function name(string $name)
    {
        $this->name = $name;

        return $this;
    }

    public function url($key)
    {
        if ($this->verb !== 'WP') {
            $path = $this->path;

            if ($key !== null && preg_match('/\{[^}]+\}/', $path, $parameter) === 1) {
                $path = Str::replaceFirst($parameter[0], rawurlencode((string) $key), $path);
            }

            return rtrim(get_home_url(), '/').'/'.trim($path, '/').'/';
        }

        if ($this->path === 'front-page') {
            return get_the_permalink(get_option('page_on_front'));
        }

        if ($this->path === 'page' || Str::startsWith($this->path, 'template-')) {
            throw_if(empty($key), 'Key paramenter is missing');

            return get_the_permalink($key);
        }

        if (Str::startsWith($this->path, 'single')) {
            throw_if(empty($key), 'Key paramenter is missing');

            return get_the_permalink($key);
        }

        if ($this->path === 'archive-post') {
            return get_the_permalink(get_option('page_for_posts'));
        }

        if (Str::startsWith($this->path, 'archive')) {
            $id = app('postTypes')->getArchiveIdFromPostType(Str::after($this->path, 'archive-'));

            return get_the_permalink($id);
        }

        if (Str::startsWith($this->path, 'taxonomy')) {
            throw_if(empty($key), 'Key paramenter is missing');

            return get_term_link($key, Str::after($this->path, 'taxonomy-'));
        }

        throw new UnexpectedValueException('Unknown route type.');
    }
}
