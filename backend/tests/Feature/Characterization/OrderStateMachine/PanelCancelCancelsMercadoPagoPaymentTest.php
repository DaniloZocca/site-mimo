<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\OrderStateMachine;

use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Mail\OrderCancelledMail;
use App\Models\Order;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\PanelOrderPaymentCanceller;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use MercadoPago\Net\MPRequest;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Characterization\Support\CapturesLogs;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\FakeMercadoPagoHttpClient;

/**
 * M-97 (PR D, OK do Zocca em 2026-12-02): o "Cancelar Pedido" do painel cancela antes no Mercado Pago o que o
 * cliente ainda poderia pagar (o QR code do PIX deixa de valer). Fail-closed: aprovado, status estranho, erro
 * ou recusa do Mercado Pago = o pedido não é cancelado e o operador vê o motivo.
 */
#[Group('characterization')]
class PanelCancelCancelsMercadoPagoPaymentTest extends CharacterizationTestCase
{
    use CapturesLogs;

    protected bool $fakeQueue = false;

    private const CUSTOMER_EMAIL = 'cliente@example.com';

    private const NOT_CANCELLED = 'Pedido não cancelado';

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->captureLogs();
    }

    private function pendingOrder(): Order
    {
        return Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create([
            'customer_email' => self::CUSTOMER_EMAIL,
            'total_cents' => 10000,
            'created_at' => now()->subHours(2),
        ]);
    }

    private function addPayment(Order $order, string $externalId, string $status = 'pending'): void
    {
        $order->payments()->create([
            'provider' => 'mercadopago', 'method' => 'pix', 'external_id' => $externalId,
            'status' => $status, 'http_status' => 201, 'order_status' => 'pending_payment',
        ]);
    }

    private function mpReturns(Order $order, int $id, string $status): void
    {
        $this->mpHttp->pushJson(FakeMercadoPagoHttpClient::payment($id, $status, $order->order_number, 100.0, 'x'), 200);
    }

    /**
     * @param  list<int>  $ids
     */
    private function mpSearchReturns(array $ids = []): void
    {
        $this->mpHttp->pushJson(FakeMercadoPagoHttpClient::searchResult($ids), 200);
    }

    private function cancelInPanel(Order $order): Testable
    {
        return Livewire::test(ListOrders::class)
            ->callTableAction('cancelOrder', $order, data: ['reason' => 'Cliente desistiu'])
            ->assertHasNoTableActionErrors();
    }

    /**
     * @return list<string> "MÉTODO caminho" de cada chamada ao Mercado Pago
     */
    private function mpCalls(): array
    {
        return array_map(
            fn (MPRequest $r): string => $r->getMethod().' '.(string) parse_url($r->getUri(), PHP_URL_PATH),
            $this->mpHttp->requests,
        );
    }

    private function assertNotCancelled(Order $order): void
    {
        $this->assertSame(OrderStatus::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, $order->productionLogs()->count());
        Mail::assertNotSent(OrderCancelledMail::class);
    }

    private function assertCancelled(Order $order): void
    {
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        $this->assertSame(1, $order->productionLogs()->where('code', ProductionLog::CODE_STATUS_CHANGE)->count());
        Mail::assertSent(OrderCancelledMail::class, 1);
    }

    private function assertNoLogHasCustomerData(): void
    {
        foreach ($this->capturedLogs as $log) {
            /** @var MessageLogged $log */
            $this->assertStringNotContainsString(self::CUSTOMER_EMAIL, $log->message.' '.json_encode($log->context));
        }
    }

    public function test_pix_pendente_e_cancelado_no_mercado_pago_e_depois_o_pedido(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'pending');
        $this->mpReturns($order, 555, 'cancelled'); // resposta do PUT

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'PUT /v1/payments/555'], $this->mpCalls());
        $this->assertSame(['status' => 'cancelled'], $this->mpHttp->lastPayload());
        $this->assertCancelled($order);
        $this->assertNoLogHasCustomerData();
    }

    public function test_aprovado_no_mercado_pago_nao_cancela_nada(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'approved');

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555'], $this->mpCalls());
        $this->assertNotCancelled($order);
        $this->assertCount(1, $this->logsAtLevels(['warning'], 'Cancelamento pelo painel recusado'));
        $this->assertNoLogHasCustomerData();
    }

    public function test_erro_na_consulta_nao_cancela(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpHttp->pushApiError(500);

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555'], $this->mpCalls());
        $this->assertNotCancelled($order);
    }

    public function test_pagamento_nao_encontrado_404_nao_cancela(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpHttp->pushApiError(404, ['message' => 'Payment not found']);

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertNotCancelled($order);
    }

    public function test_mercado_pago_recusa_o_cancelamento_e_o_pedido_fica(): void
    {
        // Ex.: o cliente pagou entre a consulta e o PUT: o Mercado Pago não cancela pagamento aprovado
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'pending');
        $this->mpHttp->pushApiError(400, ['message' => 'Invalid action']);

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'PUT /v1/payments/555'], $this->mpCalls());
        $this->assertNotCancelled($order);
    }

    public function test_cancelamento_que_volta_com_outro_status_nao_cancela_o_pedido(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'in_process');
        $this->mpReturns($order, 555, 'in_process');

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertNotCancelled($order);
    }

    public function test_pagamento_ja_recusado_ou_cancelado_nao_e_tocado_e_o_pedido_cancela(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555', 'rejected');
        $this->addPayment($order, '556');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'rejected');
        $this->mpReturns($order, 556, 'cancelled');

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'GET /v1/payments/556'], $this->mpCalls());
        $this->assertCancelled($order);
    }

    public function test_um_recusado_e_um_pendente_cancela_so_o_pendente(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555', 'rejected');
        $this->addPayment($order, '556');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'rejected');
        $this->mpReturns($order, 556, 'pending');
        $this->mpReturns($order, 556, 'cancelled');

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'GET /v1/payments/556', 'PUT /v1/payments/556'], $this->mpCalls());
        $this->assertCancelled($order);
    }

    public function test_estornado_ou_em_disputa_nao_cancela_e_mostra_o_status(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'charged_back');

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555'], $this->mpCalls());
        $this->assertNotCancelled($order);
        $this->assertStringContainsString('"charged_back"', PanelOrderPaymentCanceller::unexpectedStatusMessage('charged_back'));
        $this->assertSame(
            PanelOrderPaymentCanceller::unexpectedStatusMessage('x'),
            PanelOrderPaymentCanceller::unexpectedStatusMessage('<x>!'),
            'O status vem do Mercado Pago: só letras e _ chegam à tela.',
        );
    }

    public function test_cobranca_achada_pela_busca_tambem_e_cancelada(): void
    {
        // Timeout no checkout: a cobrança existe no Mercado Pago sem external_id gravado
        $order = $this->pendingOrder();
        $this->mpSearchReturns([777]);
        $this->mpReturns($order, 777, 'pending');
        $this->mpReturns($order, 777, 'cancelled');

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/777', 'PUT /v1/payments/777'], $this->mpCalls());
        $this->assertCancelled($order);
    }

    public function test_sem_pagamento_nenhum_no_mercado_pago_cancela_o_pedido(): void
    {
        $order = $this->pendingOrder();
        $order->payments()->create([
            'provider' => 'mercadopago', 'method' => 'pix', 'status' => 'error', 'http_status' => 502, 'order_status' => 'pending_payment',
        ]);
        $this->mpSearchReturns();

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search'], $this->mpCalls());
        $this->assertCancelled($order);
    }

    public function test_busca_com_erro_nao_cancela(): void
    {
        $order = $this->pendingOrder();
        $this->mpHttp->pushException(new RuntimeException('timeout'));

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertNotCancelled($order);
    }

    public function test_tela_desatualizada_nao_chama_o_mercado_pago(): void
    {
        // A tela abriu com o pedido pendente; o webhook aprovou antes do clique em "Sim, cancelar"
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $component = Livewire::test(ListOrders::class)
            ->mountTableAction('cancelOrder', $order)
            ->setTableActionData(['reason' => 'Sem pagamento']);
        Order::query()->whereKey($order->id)->update(['status' => OrderStatus::IN_QUEUE->value]);

        // O Filament relê o pedido (botão some) e a ação confere de novo antes do Mercado Pago: nada é chamado
        $component->callMountedTableAction();

        $this->assertSame([], $this->mpCalls());
        $this->assertSame(OrderStatus::IN_QUEUE, $order->fresh()->status);
        $this->assertSame(0, $order->productionLogs()->count());
    }

    public function test_pedido_recente_sem_cobranca_gravada_nao_e_cancelado(): void
    {
        // Checkout em andamento: a linha de order_payments só é gravada depois da resposta do Mercado Pago
        $order = $this->pendingOrder();
        $order->forceFill(['created_at' => now()->subMinutes(29)])->save();

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame([], $this->mpCalls());
        $this->assertNotCancelled($order);
    }

    public function test_cobranca_nao_gravada_achada_pela_busca_junto_com_a_gravada(): void
    {
        // 1ª tentativa gravada e recusada; uma 2ª cobrança existe no Mercado Pago sem ter sido gravada
        $order = $this->pendingOrder();
        $this->addPayment($order, '555', 'rejected');
        $this->mpSearchReturns([555, 777]);
        $this->mpReturns($order, 555, 'rejected');
        $this->mpReturns($order, 777, 'pending');
        $this->mpReturns($order, 777, 'cancelled');

        $this->cancelInPanel($order)->assertNotified('Pedido Cancelado');

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'GET /v1/payments/777', 'PUT /v1/payments/777'], $this->mpCalls());
        $this->assertCancelled($order);
    }

    public function test_um_aprovado_entre_dois_nao_cancela_nenhum_no_mercado_pago(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->addPayment($order, '556');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'pending');
        $this->mpReturns($order, 556, 'approved');

        $this->cancelInPanel($order)->assertNotified(self::NOT_CANCELLED);

        $this->assertSame(['GET /v1/payments/search', 'GET /v1/payments/555', 'GET /v1/payments/556'], $this->mpCalls());
        $this->assertNotCancelled($order);
    }

    public function test_segundo_cancelamento_falha_e_o_aviso_conta_o_primeiro(): void
    {
        $order = $this->pendingOrder();
        $this->addPayment($order, '555');
        $this->addPayment($order, '556');
        $this->mpSearchReturns();
        $this->mpReturns($order, 555, 'pending');
        $this->mpReturns($order, 556, 'pending');
        $this->mpReturns($order, 555, 'cancelled');
        $this->mpHttp->pushApiError(500);

        $this->assertSame(
            PanelOrderPaymentCanceller::MESSAGE_CANCEL_FAILED.' Atenção: 1 pagamento(s) pendente(s) deste pedido já foram cancelados no Mercado Pago.',
            app(PanelOrderPaymentCanceller::class)->cancelOpenPayments($order),
        );
        $this->assertSame(OrderStatus::PENDING_PAYMENT, $order->fresh()->status);
    }
}
