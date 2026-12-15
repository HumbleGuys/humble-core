<?php

declare(strict_types=1);

use HumbleCore\App\Application;
use HumbleCore\Routing\Router;
use HumbleCore\Support\Facades\Route;

it('boots configured providers through the application lifecycle', function (): void {
    $app = $this->bootApplication();

    expect($app->isBooted())->toBeTrue()
        ->and(app())->toBe($app)
        ->and($app->publicPath())->toBe(dirname(__DIR__).'/public_html');
});

it('uses production-safe defaults when environment variables are missing', function (): void {
    unset($_ENV['APP_ENV'], $_ENV['APP_DEBUG']);
    $_ENV['APP_RUNNING_IN_CONSOLE'] = 'false';

    try {
        $this->app = new Application(dirname(__DIR__), dirname(__DIR__));

        expect($this->app->isProduction())->toBeTrue()
            ->and($this->app->isLocal())->toBeFalse();
    } finally {
        unset($_ENV['APP_RUNNING_IN_CONSOLE']);
    }
});

it('clears cached facade instances when a new application is constructed', function (): void {
    $firstApp = $this->bootApplication();
    $firstApp->singleton('router', fn (): Router => new Router);
    Route::get('first', fn (): string => 'first');

    expect(Route::getFacadeRoot())->toBe($firstApp->make('router'));

    $secondApp = $this->bootApplication();
    $secondApp->singleton('router', fn (): Router => new Router);

    /** @var Router $secondRouter */
    $secondRouter = $secondApp->make('router');

    $routeFile = tempnam(sys_get_temp_dir(), 'humble-core-api-routes-');
    file_put_contents($routeFile, <<<'PHP'
<?php

use HumbleCore\Support\Facades\Route;

Route::post('example/submit', fn (): array => ['ok' => true])->allowCrossOrigin();
PHP);

    try {
        $secondRouter->loadApiRoutesFrom($routeFile);
    } finally {
        @unlink($routeFile);
    }

    expect(Route::getFacadeRoot())->toBe($secondRouter)
        ->and($secondRouter->getRoutes())->toHaveCount(1)
        ->and($secondRouter->getRoutes()[0]->path)->toBe('/api/example/submit')
        ->and($secondRouter->getRoutes()[0]->allowsCrossOrigin())->toBeTrue();
});
