<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\Console;

use App\Console\Commands\CheckProductionConfigCommand;
use App\Enums\OrderStatus;
use App\Mail\OrderCancelledMail;
use App\Models\Order;
use App\Models\ProductionLog;
use App\Services\UnpaidOrderAutoCanceller;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Characterization\Support\CapturesLogs;
use Tests\Feature\Characterization\Support\ChangesOrderRightBeforeStatusUpdate;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\FakeMercadoPagoHttpClient;

/**
 * M-97: cancelamento automático de pedido não pago depois de 1 dia (regras do Zocca em 2026-12-02).
 */
#[Group('characterization')]
class UnpaidOrderAutoCancelTest extends CharacterizationTestCase
{
    use CapturesLogs;
    use ChangesOrderRightBeforeStatusUpdate;

    protected bool $fakeQueue = false;

    private const CUSTOMER_EMAIL = 'cliente@example.com';

    private int $nextPaymentId = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync', 'pedidos.auto_cancel_enabled' => true]);
    }

    private function canceller(): UnpaidOrderAutoCanceller
    {
        return app(UnpaidOrderAutoCanceller::class);
    }

    private function pendingOrder(int $hoursAgo, array $attributes = []): Order
    {
        return Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create([
            'customer_email' => self::CUSTOMER_EMAIL,
            'created_at' => now()->subHours($hoursAgo),
            ...$attributes,
        ]);
    }

    private function addPayment(Order $order, ?string $externalId = null, string $method = 'pix'): string
    {
        $externalId ??= (string) $this->nextPaymentId++;
        $order->payments()->create([
            'provider' => 'mercadopago', 'method' => $method, 'external_id' => $externalId,
            'status' => 'pending', 'http_status' => 201, 'order_status' => 'pending_payment',
        ]);

        return $externalId;
    }

    private function mpReturns(Order $order, string $id, string $status, ?string $expiration = null): void
    {
        $this->mpHttp->pushJson(
            FakeMercadoPagoHttpClient::payment((int) $id, $status, $order->order_number, $order->total_cents / 100, 'x')
                + ['date_of_expiration' => $expiration],
            200,
        );
    }

    /**
     * Resposta da busca /v1/payments/search?external_reference=… (pedido sem external_id gravado).
     *
     * @param  list<int>  $ids
     */
    private function mpSearchReturns(array $ids = []): void
    {
        $this->mpHttp->pushJson([
            'paging' => ['total' => count($ids), 'limit' => 50, 'offset' => 0],
            'results' => array_map(fn (int $id): array => ['id' => $id], $ids),
        ], 200);
    }

    private function assertUntouched(Order $order): void
    {
        $this->assertSame(OrderStatus::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, $order->productionLogs()->count());
    }

    private function assertNoLogHasCustomerData(): void
    {
        foreach ($this->capturedLogs as $log) {
            /** @var MessageLogged $log */
            $this->assertStringNotContainsString(self::CUSTOMER_EMAIL, $log->message.' '.json_encode($log->context));
        }
    }

    public function test_pedido_de_25_horas_sem_pagamento_e_cancelado_com_log_publico_e_email(): void
    {
        $order = $this->pendingOrder(25);
        $this->mpSearchReturns([]);

        $result = $this->canceller()->run();

        $this->assertSame(['checked' => 1, 'cancelled' => 1, 'skipped' => 0], $result);
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        $log = $order->productionLogs()->sole();
        $this->assertSame(
            ['pending_payment', 'cancelled', UnpaidOrderAutoCanceller::CANCELLATION_NOTE, ProductionLog::CODE_STATUS_CHANGE, false],
            [$log->previous_status, $log->new_status, $log->notes, $log->code, $log->is_internal]
        );
        Mail::assertSent(OrderCancelledMail::class, fn (OrderCancelledMail $m): bool => $m->hasTo(self::CUSTOMER_EMAIL));
        // Sem pagamento gravado: buscou no Mercado Pago pelo número do pedido
        $this->assertCount(1, $this->mpHttp->requests);
        $this->assertStringContainsString('external_reference='.$order->order_number, $this->mpHttp->requests[0]->getUri());
    }

    public function test_pedido_de_23_horas_fica_intocado(): void
    {
        $order = $this->pendingOrder(23);
        $this->addPayment($order);

        $this->assertSame(['checked' => 0, 'cancelled' => 0, 'skipped' => 0], $this->canceller()->run());

        $this->assertUntouched($order);
        $this->assertSame([], $this->mpHttp->requests);
    }

    public function test_linha_de_pagamento_sem_external_id_conta_como_sem_pagamento(): void
    {
        $order = $this->pendingOrder(30);
        $order->payments()->create(['provider' => 'mercadopago', 'method' => 'pix', 'external_id' => null, 'status' => 'error', 'http_status' => 502, 'order_status' => 'pending_payment']);
        $this->mpSearchReturns([]);

        $this->canceller()->run();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_cobranca_criada_num_timeout_do_checkout_e_achada_pela_busca_e_segura_o_pedido(): void
    {
        // Revisão de segurança: o gateway deu timeout, o checkout gravou só a linha de erro, mas o cartão foi aprovado
        $order = $this->pendingOrder(30);
        $order->payments()->create(['provider' => 'mercadopago', 'method' => 'credit_card', 'external_id' => null, 'status' => 'error', 'http_status' => 502, 'order_status' => 'pending_payment']);
        $this->mpSearchReturns([4242]);
        $this->mpReturns($order, '4242', 'approved');
        $this->captureLogs();

        $this->canceller()->run();

        $this->assertUntouched($order);
        $this->assertCount(1, $this->logsAtLevels(['warning'], 'pagamento foi aprovado'));
        Mail::assertNothingOutgoing();
    }

    public function test_busca_com_erro_nao_cancela(): void
    {
        $order = $this->pendingOrder(30);
        $this->mpHttp->pushApiError(500);

        $this->canceller()->run();

        $this->assertUntouched($order);
    }

    public function test_pix_pendente_no_prazo_fica_intocado_ate_o_vencimento(): void
    {
        $order = $this->pendingOrder(25);
        $id = $this->addPayment($order);
        $this->mpReturns($order, $id, 'pending', now()->addHours(5)->toIso8601String());

        $this->canceller()->run();
        $this->assertUntouched($order);

        // Antes do vencimento a rodada nem consulta o Mercado Pago
        $this->travel(4)->hours();
        $this->assertSame(['checked' => 0, 'cancelled' => 0, 'skipped' => 1], $this->canceller()->run());
        $this->assertCount(1, $this->mpHttp->requests);

        // Vencido: o Mercado Pago já devolve cancelado
        $this->travel(2)->hours();
        $this->mpReturns($order, $id, 'cancelled', now()->subHour()->toIso8601String());
        $this->canceller()->run();
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_pendente_com_vencimento_ja_passado_e_cancelado(): void
    {
        $order = $this->pendingOrder(26);
        $id = $this->addPayment($order);
        // Formato do Mercado Pago, em outro fuso (-04:00): 31 min depois do vencimento
        $this->mpReturns($order, $id, 'pending', now()->subMinutes(31)->setTimezone('-04:00')->format('Y-m-d\TH:i:s.vP'));

        $this->canceller()->run();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_vencido_ha_pouco_espera_a_folga_de_30_minutos(): void
    {
        $order = $this->pendingOrder(26);
        $id = $this->addPayment($order);
        $this->mpReturns($order, $id, 'pending', now()->subMinute()->toIso8601String());

        $this->canceller()->run();
        $this->assertUntouched($order);

        // Não confere de novo antes de vencimento + folga
        $this->travel(28)->minutes();
        $this->assertSame(['checked' => 0, 'cancelled' => 0, 'skipped' => 1], $this->canceller()->run());

        $this->travel(2)->minutes();
        $this->mpReturns($order, $id, 'pending', now()->subMinutes(31)->toIso8601String());
        $this->canceller()->run();
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_pagamento_cancelado_ou_recusado_no_mercado_pago_deixa_cancelar(): void
    {
        $pix = $this->pendingOrder(30);
        $card = $this->pendingOrder(29);
        $pixId = $this->addPayment($pix);
        $cardId = $this->addPayment($card, method: 'credit_card');
        $this->mpReturns($pix, $pixId, 'cancelled');
        $this->mpReturns($card, $cardId, 'rejected');

        $this->assertSame(['checked' => 2, 'cancelled' => 2, 'skipped' => 0], $this->canceller()->run());
    }

    public function test_um_pagamento_recusado_e_outro_no_prazo_seguram_o_pedido(): void
    {
        $order = $this->pendingOrder(30);
        $first = $this->addPayment($order);
        $second = $this->addPayment($order);
        $this->mpReturns($order, $first, 'rejected');
        $this->mpReturns($order, $second, 'pending', now()->addHour()->toIso8601String());

        $this->canceller()->run();

        $this->assertUntouched($order);
    }

    public function test_aprovado_no_mercado_pago_nao_cancela_e_avisa_uma_vez_por_dia(): void
    {
        $order = $this->pendingOrder(30);
        $id = $this->addPayment($order);
        $this->captureLogs();

        foreach (range(1, 3) as $round) {
            $this->mpReturns($order, $id, 'approved');
            $this->canceller()->run();
            $this->travel(2)->hours();
        }

        $this->assertUntouched($order);
        $this->assertCount(3, $this->mpHttp->requests);
        $warnings = $this->logsAtLevels(['warning'], 'pagamento foi aprovado');
        $this->assertCount(1, $warnings);
        $this->assertSame(['order_number' => $order->order_number, 'decision' => 'aprovado_sem_confirmacao'], $warnings[0]->context);
        $this->assertNoLogHasCustomerData();
        Mail::assertNothingOutgoing();
    }

    public function test_in_process_sem_vencimento_depois_de_3_dias_fica_intocado(): void
    {
        $order = $this->pendingOrder(72);
        $id = $this->addPayment($order, method: 'credit_card');
        $this->captureLogs();

        $this->mpReturns($order, $id, 'in_process');
        $this->canceller()->run();
        $this->travel(2)->hours();
        $this->mpReturns($order, $id, 'in_process');
        $this->canceller()->run();
        $this->travel(1)->day();
        $this->mpReturns($order, $id, 'in_process');
        $this->canceller()->run();

        $this->assertUntouched($order);
        // Aviso no máximo 1 vez por dia: 2 dias diferentes = 2 avisos
        $this->assertCount(2, $this->logsAtLevels(['warning'], 'sem data de vencimento'));
    }

    public function test_pagamento_nao_encontrado_404_nao_cancela_e_loga(): void
    {
        $order = $this->pendingOrder(30);
        $this->addPayment($order);
        $this->mpHttp->pushApiError(404, ['message' => 'Payment not found']);
        $this->captureLogs();

        $this->canceller()->run();

        $this->assertUntouched($order);
        $this->assertCount(1, $this->logsAtLevels(['warning'], 'não foi possível consultar'));
        $this->assertNoLogHasCustomerData();
    }

    public function test_erro_na_consulta_nao_cancela(): void
    {
        $order = $this->pendingOrder(30);
        $this->addPayment($order);
        $this->mpHttp->pushException(new RuntimeException('timeout'));

        $this->canceller()->run();

        $this->assertUntouched($order);
    }

    public function test_pedido_em_revisao_nunca_e_cancelado_nem_consultado(): void
    {
        $order = $this->pendingOrder(200);
        $order->productionLogs()->create([
            'previous_status' => 'pending_payment', 'new_status' => 'pending_payment', 'notes' => 'divergência',
            'code' => ProductionLog::CODE_PAYMENT_REVIEW, 'reference' => '1', 'is_internal' => true, 'created_at' => now(),
        ]);

        $this->assertSame(['checked' => 0, 'cancelled' => 0, 'skipped' => 0], $this->canceller()->run());

        $this->assertSame(OrderStatus::PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame([], $this->mpHttp->requests);
    }

    public function test_pedido_pago_ou_em_producao_fica_intocado(): void
    {
        $paid = Order::factory()->status(OrderStatus::IN_QUEUE)->create(['created_at' => now()->subDays(3)]);

        $this->canceller()->run();

        $this->assertSame(OrderStatus::IN_QUEUE, $paid->fresh()->status);
    }

    public function test_webhook_aprova_entre_a_consulta_e_o_update_e_nada_e_cancelado(): void
    {
        $order = $this->pendingOrder(30);
        $id = $this->addPayment($order);
        $this->mpReturns($order, $id, 'cancelled');
        $this->changeOrderRightBeforeStatusUpdate($order, fn () => Order::whereKey($order->getKey())->update(['status' => OrderStatus::IN_QUEUE->value]));

        $this->assertSame(['checked' => 1, 'cancelled' => 0, 'skipped' => 0], $this->canceller()->run());

        $this->assertSame(OrderStatus::IN_QUEUE, $order->fresh()->status);
        $this->assertSame(0, $order->productionLogs()->count());
        Mail::assertNothingOutgoing();
    }

    public function test_pedido_entra_em_revisao_entre_a_consulta_e_o_update_e_nada_e_cancelado(): void
    {
        $order = $this->pendingOrder(30);
        $id = $this->addPayment($order);
        $this->mpReturns($order, $id, 'cancelled');
        $this->changeOrderRightBeforeStatusUpdate($order, fn () => $order->productionLogs()->create([
            'previous_status' => 'pending_payment', 'new_status' => 'pending_payment', 'notes' => 'divergência',
            'code' => ProductionLog::CODE_PAYMENT_REVIEW, 'reference' => $id, 'is_internal' => true, 'created_at' => now(),
        ]));

        $this->canceller()->run();

        $this->assertSame(OrderStatus::PENDING_PAYMENT, $order->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_rodada_confere_no_maximo_20_pedidos(): void
    {
        $orders = collect(range(1, 25))->map(fn (int $i): Order => $this->pendingOrder(100 - $i));
        foreach (range(1, 20) as $i) {
            $this->mpSearchReturns([]);
        }

        $this->assertSame(['checked' => 20, 'cancelled' => 20, 'skipped' => 0], $this->canceller()->run());
        $this->assertSame(5, Order::where('status', OrderStatus::PENDING_PAYMENT->value)->count());
        // Os mais antigos primeiro
        $this->assertSame(OrderStatus::CANCELLED, $orders->first()->fresh()->status);
        $this->assertSame(OrderStatus::PENDING_PAYMENT, $orders->last()->fresh()->status);
    }

    public function test_25_pedidos_presos_nao_seguram_o_vencido_na_rodada(): void
    {
        // 25 cartões em análise sem vencimento, mais antigos; as duas primeiras rodadas marcam todos como presos
        $stuck = collect(range(1, 25))->map(function (int $i): Order {
            $order = $this->pendingOrder(200 - $i);
            $id = $this->addPayment($order, method: 'credit_card');
            $this->mpReturns($order, $id, 'in_process');

            return $order;
        });
        $this->canceller()->run();
        $this->canceller()->run();
        $this->assertCount(25, $this->mpHttp->requests);

        // Chega um pedido vencido (mais novo de todos): é cancelado na rodada seguinte, com 1 só consulta
        $expired = $this->pendingOrder(25);
        $id = $this->addPayment($expired);
        $this->mpReturns($expired, $id, 'cancelled');
        $this->travel(10)->minutes();

        $result = $this->canceller()->run();

        $this->assertSame(['checked' => 1, 'cancelled' => 1, 'skipped' => 25], $result);
        $this->assertSame(OrderStatus::CANCELLED, $expired->fresh()->status);
        $this->assertCount(26, $this->mpHttp->requests);
        $stuck->each(fn (Order $order) => $this->assertUntouched($order));
    }

    public function test_preso_volta_a_ser_conferido_depois_da_rodada_seguinte(): void
    {
        $order = $this->pendingOrder(30);
        $id = $this->addPayment($order, method: 'credit_card');
        $this->mpReturns($order, $id, 'in_process');
        $this->canceller()->run();

        // Rodada seguinte (1 h depois): ainda pulado, para os outros passarem
        $this->travel(60)->minutes();
        $this->assertSame(['checked' => 0, 'cancelled' => 0, 'skipped' => 1], $this->canceller()->run());

        // Duas rodadas depois: conferido de novo
        $this->travel(60)->minutes();
        $this->mpReturns($order, $id, 'rejected');
        $this->canceller()->run();
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_dry_run_lista_sem_cancelar_nem_marcar(): void
    {
        config(['pedidos.auto_cancel_enabled' => false]);
        $none = $this->pendingOrder(30);
        $approved = $this->pendingOrder(29);
        $id = $this->addPayment($approved);
        $this->mpSearchReturns([]);
        $this->mpReturns($approved, $id, 'approved');

        $this->artisan('mimoo:cancelar-pedidos-nao-pagos', ['--dry-run' => true])
            ->expectsTable(['Pedido', 'Criado há (horas)', 'O que aconteceria'], [
                [$none->order_number, 30, 'seria cancelado'],
                [$approved->order_number, 29, 'NÃO cancela: Mercado Pago diz aprovado (verificar)'],
            ])
            ->expectsOutputToContain('Simulação: nada foi cancelado.')
            ->assertSuccessful();

        $this->assertUntouched($none);
        $this->assertUntouched($approved);
        Mail::assertNothingOutgoing();

        // Nada ficou marcado: a rodada de verdade confere os dois
        config(['pedidos.auto_cancel_enabled' => true]);
        $this->mpSearchReturns([]);
        $this->mpReturns($approved, $id, 'approved');
        $this->assertSame(['checked' => 2, 'cancelled' => 1, 'skipped' => 0], $this->canceller()->run());
    }

    public function test_comando_desligado_nao_cancela(): void
    {
        config(['pedidos.auto_cancel_enabled' => false]);
        $order = $this->pendingOrder(30);

        $this->artisan('mimoo:cancelar-pedidos-nao-pagos')
            ->expectsOutputToContain('Cancelamento automático desligado')
            ->assertFailed();

        $this->assertUntouched($order);
    }

    public function test_comando_ligado_cancela_e_resume(): void
    {
        $order = $this->pendingOrder(30);
        $this->mpSearchReturns([]);

        $this->artisan('mimoo:cancelar-pedidos-nao-pagos')
            ->expectsOutputToContain('Conferidos: 1. Cancelados: 1. Pulados (conferir depois): 0.')
            ->assertSuccessful();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_agendamento_de_hora_em_hora_so_roda_ligado(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => $e->description === 'cancelar-pedidos-nao-pagos');

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        config(['pedidos.auto_cancel_enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
        config(['pedidos.auto_cancel_enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_check_production_avisa_quando_desligado(): void
    {
        $this->assertSame([], CheckProductionConfigCommand::autoCancelWarnings(true));
        $this->assertStringContainsString('MIMOO_AUTO_CANCEL_ENABLED desligado', CheckProductionConfigCommand::autoCancelWarnings(false)[0]);
    }

    public function test_variavel_nasce_desligada(): void
    {
        $this->assertStringContainsString("env('MIMOO_AUTO_CANCEL_ENABLED', false)", (string) file_get_contents(config_path('pedidos.php')));
        $this->assertMatchesRegularExpression('/^MIMOO_AUTO_CANCEL_ENABLED=false$/m', (string) file_get_contents(base_path('.env.example')));
    }
}
