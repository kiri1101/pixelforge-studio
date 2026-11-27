<?php

namespace App\Providers;

use App\Audit\BindingSummary;
use App\Audit\OperationalLogger;
use App\Audit\Redactor;
use App\Pixelforge\FakeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FakeTransport::class);

        $this->app->singleton(OperationalLogger::class, fn (): OperationalLogger => new OperationalLogger(
            new Redactor,
            function (string $line): void {
                file_put_contents((string) config('logging.operational_stream'), $line.PHP_EOL, FILE_APPEND);
            },
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->logQueries();
    }

    protected function logQueries(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            app(OperationalLogger::class)->log('db.query', [
                'sql' => trim((string) preg_replace('/\s+/', ' ', $query->sql)),
                'bindings' => BindingSummary::of($query->bindings),
                'ms' => $query->time,
            ]);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
