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

        Filter::add('template_include', function ($template) use ($router) {
            try {
                if (app()->isProduction() && app()->isUnderConstruction() && ! is_user_logged_in()) {
                    if (! empty($router->underConstructionHandler)) {
                        $this->app->make(WordPressRouteResultHandler::class)->send(
                            call_user_func($router->underConstructionHandler)
                        );

                        return;
                    }

                    echo get_bloginfo('name');

                    return;
                }

                $this->app->make(WordPressRouteResultHandler::class)->send(
                    $router->initWp($template)
                );
            } catch (\Throwable $e) {
                $router->serverErrorResponse($e)->send();

                exit();
            }
        });
    }

    public function boot()
    {
        app('router')->resolveRoute();
    }
}
