<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\TimingSafeEloquentUserProvider;
use App\Queue\PrivacySafeFailedJobProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // M-47: failed_jobs.exception sem mensagem nem trace (dados pessoais). Só troca o driver padrão
        // (database-uuids); os outros drivers ficam como o Laravel monta.
        $this->app->extend('queue.failer', function (FailedJobProviderInterface $failer, Application $app): FailedJobProviderInterface {
            if ($failer::class !== DatabaseUuidFailedJobProvider::class) {
                return $failer;
            }

            $config = $app['config']['queue.failed'];

            return new PrivacySafeFailedJobProvider($app['db'], $config['database'], $config['table']);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // 1. Garantia e Integridade da pasta temporária do Livewire 3 e uploads públicos
        $livewireTmp = storage_path('app/livewire-tmp');
        if (! File::exists($livewireTmp)) {
            File::makeDirectory($livewireTmp, 0775, true, true);
        }

        $productsDir = storage_path('app/public/products');
        if (! File::exists($productsDir)) {
            File::makeDirectory($productsDir, 0775, true, true);
        }

        // 1. Resolução dinâmica de Root URL e porta local (:8000) para prevenir 403 / CORS em URLs assinadas do Livewire
        if (! empty(config('app.url'))) {
            if (app()->isProduction() || str_starts_with(config('app.url'), 'https://')) {
                URL::forceScheme('https');
            }

            // Em desenvolvimento local, sincroniza dinamicamente com o Host da requisição (localhost vs 127.0.0.1)
            if (app()->environment('local', 'testing') && ! app()->runningInConsole()) {
                $host = Request::server('HTTP_HOST');
                if ($host) {
                    $scheme = Request::isSecure() ? 'https' : 'http';
                    URL::forceRootUrl("{$scheme}://{$host}");
                }
            } elseif (! app()->runningInConsole()) {
                URL::forceRootUrl(config('app.url'));
            }
        }

        // 2. Limites da conta de cliente (M-26): por IP e, onde há e-mail, por IP + e-mail.
        $this->configureAccountRateLimiters();

        // M-100: provedor de contas que confere uma senha de mentira quando o e-mail não tem conta, para o
        // login (loja e painel) responder no mesmo tempo com e sem conta (config/auth.php, driver abaixo).
        Auth::provider('timing-safe-eloquent', fn (Application $app, array $config): TimingSafeEloquentUserProvider => new TimingSafeEloquentUserProvider($app['hash'], $config['model']));

        // 3. Listeners de app/Listeners são registrados pela descoberta automática do Laravel 11
        // (não repetir com Event::listen aqui: cada listener rodaria duas vezes).
    }

    private function configureAccountRateLimiters(): void
    {
        $ipAndEmail = fn (HttpRequest $request): string => $request->ip().'|'.mb_strtolower(trim((string) $request->input('email')));

        RateLimiter::for('conta-login', fn (HttpRequest $request): array => [
            Limit::perMinute(5)->by('login:'.$ipAndEmail($request)),
            Limit::perMinute(20)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('conta-register', fn (HttpRequest $request): Limit => Limit::perMinute(3)->by('register:'.$request->ip()));

        RateLimiter::for('conta-forgot', fn (HttpRequest $request): array => [
            Limit::perMinute(3)->by('forgot:'.$ipAndEmail($request)),
            Limit::perMinute(10)->by('forgot-ip:'.$request->ip()),
        ]);

        RateLimiter::for('conta-reset', fn (HttpRequest $request): Limit => Limit::perMinute(5)->by('reset:'.$request->ip()));

        RateLimiter::for('conta-verify', fn (HttpRequest $request): Limit => Limit::perMinute(6)->by('verify:'.$request->ip()));

        RateLimiter::for('conta-resend', fn (HttpRequest $request): Limit => Limit::perMinute(3)->by(
            'resend:'.($request->user('customer')?->getAuthIdentifier() ?? $request->ip())
        ));

        RateLimiter::for('conta', fn (HttpRequest $request): Limit => Limit::perMinute(60)->by('conta:'.$request->ip()));

        // M-105 (Mimoo PDV): pareamento por IP (o código do QR tem 128 bits; o limite só barra varredura) e
        // sync por aparelho (o middleware pos.device já identificou o aparelho antes do limite).
        RateLimiter::for('pos-pair', fn (HttpRequest $request): Limit => Limit::perMinute(5)->by('pos-pair:'.$request->ip()));
        RateLimiter::for('pos-sync', fn (HttpRequest $request): Limit => Limit::perMinute(60)->by(
            'pos-sync:'.($request->attributes->get('pos_device')?->getKey() ?? $request->ip())
        ));
    }
}
