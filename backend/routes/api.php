<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\Conta\AccountController;
use App\Http\Controllers\Api\Conta\CustomerOrdersController;
use App\Http\Controllers\Api\Conta\EmailVerificationController;
use App\Http\Controllers\Api\Conta\PasswordResetController;
use App\Http\Controllers\Api\MercadoPagoWebhookController;
use App\Http\Controllers\Api\OrderTrackingController;
use App\Http\Controllers\Api\Pos\PosPairController;
use App\Http\Controllers\Api\Pos\PosSyncController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ShippingController;
use App\Http\Middleware\AuthenticatePosDevice;
use App\Models\Category;
use App\Models\Color;
use App\Models\Size;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - MIMOO LAB 3D Studio
|--------------------------------------------------------------------------
*/

// =========================================================================
// 1. Catálogo e Produtos (Público com Cache/Eager Loading)
// =========================================================================
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product:slug}', [ProductController::class, 'show']);

Route::get('/categories', function () {
    return response()->json(
        Category::withCount('products')->get()
    );
});

// colors e sizes não têm coluna is_active: as rotas listam todos os registros
// (decisão pendente em docs/coordenacao.md; a disponibilidade da cor vem em in_stock).
Route::get('/colors', function () {
    return response()->json(
        Color::orderBy('name')->get()
    );
});

Route::get('/sizes', function () {
    return response()->json(
        Size::orderBy('name')->get()
    );
});

// =========================================================================
// 2. Checkout & Pagamentos (Rate Limited: 10 req/min)
// =========================================================================
// O 3º parâmetro do throttle é o prefixo do contador: cada grupo tem o seu,
// para que rastreio e frete não consumam o limite do checkout (bug #18).
Route::middleware(['throttle:10,1,checkout'])->group(function (): void {
    Route::post('/checkout', CheckoutController::class);
});

// =========================================================================
// 3. Rastreamento Público de Encomendas (Anti-IDOR / LGPD / Throttle: 10,1)
// =========================================================================
Route::middleware(['throttle:10,1,tracking'])->group(function (): void {
    Route::post('/orders/track', OrderTrackingController::class);
});

// =========================================================================
// 4. Cotação de Frete Dinâmica & Logística (Throttle: 30,1)
// =========================================================================
Route::middleware(['throttle:30,1,shipping'])->group(function (): void {
    Route::post('/shipping/calculate', [ShippingController::class, 'calculate']);
});

// =========================================================================
// 5. Webhooks de Pagamento (Mercado Pago - HMAC Validated, Throttle: 120,1)
// =========================================================================
// M-100 (S10): 120 por minuto por IP. O Mercado Pago manda 2 ou 3 avisos por pagamento; acima do limite o 429
// (com Retry-After) faz ele reenviar depois, sem perder o aviso. O limite por IP supõe a API sem CDN na frente
// (o IP visto é o do Mercado Pago); se um dia ligar a CDN no api., revise este limite (docs/deploy-hostinger.md).
Route::middleware(['throttle:120,1,mercadopago-webhook'])->group(function (): void {
    Route::post('/webhooks/mercadopago', MercadoPagoWebhookController::class);
});

// =========================================================================
// 6. Conta de cliente (M-26): sessão em cookie httpOnly + CSRF (grupo web)
// =========================================================================
// O front manda credentials: 'include' e o cabeçalho X-XSRF-TOKEN, com o valor do cookie XSRF-TOKEN
// que GET /api/conta/csrf-cookie (e as demais respostas de sucesso deste grupo) devolve.
// Só estas rotas usam sessão; checkout, frete e rastreio não.
Route::prefix('conta')->middleware(['web'])->group(function (): void {
    Route::get('/csrf-cookie', fn () => response()->noContent())->middleware('throttle:conta');
    Route::post('/register', [AccountController::class, 'register'])->middleware('throttle:conta-register');
    Route::post('/login', [AccountController::class, 'login'])->middleware('throttle:conta-login');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:conta-forgot');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:conta-reset');

    Route::middleware(['auth:customer', 'auth.session'])->group(function (): void {
        Route::get('/me', [AccountController::class, 'me'])->middleware('throttle:conta');
        Route::post('/logout', [AccountController::class, 'logout'])->middleware('throttle:conta');
        Route::get('/orders', CustomerOrdersController::class)->middleware('throttle:conta');
        Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
            ->middleware('throttle:conta-resend');
        Route::post('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware('throttle:conta-verify')
            ->name('conta.verification.verify');
    });
});

// =========================================================================
// 7. Mimoo PDV (M-105): sync do app de vendas em feiras (repositório app-mimoo-vendas-fisicas)
// =========================================================================
// Sem sessão nem CSRF: o celular se identifica pelo token do aparelho (Authorization: Bearer), ganho no
// pareamento pelo QR. Contrato em docs/api/pos-sync.yaml do app. Corpo até 128 KB (M-81, 413 payload_too_large).
Route::prefix('pos')->group(function (): void {
    Route::post('/devices/pair', PosPairController::class)->middleware('throttle:pos-pair');

    Route::middleware([AuthenticatePosDevice::class, 'throttle:pos-sync'])->group(function (): void {
        Route::post('/sync/push', [PosSyncController::class, 'push']);
        Route::get('/sync/pull', [PosSyncController::class, 'pull']);
    });
});
