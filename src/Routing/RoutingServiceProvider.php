<?php

namespace HumbleCore\Routing;

use HumbleCore\Support\Facades\Filter;
use Illuminate\Support\ServiceProvider;

class RoutingServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(Router::class, function () {
            return new Router;
        });
        $this->app->alias(Router::class, 'router');

        $this->app->singleton(WordPressRouteResultHandler::class);

        $router = $this->app->make(Router::class);

        // Run HEAD through the same template and middleware as GET. Leave
        // endpoints handled directly by the WordPress template loader alone.
        Filter::add('exit_on_http_head', static fn ($exit): bool => (bool) $exit
            && (is_robots() || is_favicon() || is_feed() || is_trackback()));

        Filter::add('template_include', function ($template) use ($router) {
            try {
                if (app()->isProduction() && app()->isUnderConstruction() && ! is_user_logged_in()) {
                    $result = $router->underConstructionHandler
                        ? call_user_func($router->underConstructionHandler)
                        : get_bloginfo('name');
                    $response = $this->app->make(WordPressRouteResultHandler::class)->toResponse($result);
                } else {
                    $response = $router->initWp($template);
                }

                $response->prepare(request())->send();
            } catch (\Throwable $e) {
                $router->serverErrorResponse($e)->prepare(request())->send();

                exit();
            }
        });
    }

    public function boot()
    {
        app('router')->resolveRoute();
    }
}
