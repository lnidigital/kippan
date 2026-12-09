<?php

namespace App\Providers;

use App\Tallora\LedgerMemo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Per request (and per queued job), never shared between them.
        $this->app->scoped(LedgerMemo::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->forgetLedgersOnWrite();
    }

    /**
     * Any insert, update or delete makes the ledgers built so far in this
     * request out of date, bulk changes and raw queries included.
     */
    private function forgetLedgersOnWrite(): void
    {
        // And at the end of every request, for servers that keep the app between them.
        Event::listen(RequestHandled::class, function (): void {
            if ($this->app->resolved(LedgerMemo::class)) {
                $this->app->make(LedgerMemo::class)->flush();
            }
        });

        DB::listen(function (QueryExecuted $query): void {
            if (! $this->app->resolved(LedgerMemo::class)) {
                return;
            }

            $memo = $this->app->make(LedgerMemo::class);

            if (! $memo->isEmpty() && preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $memo->flush();
            }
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
