<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\OrderStateMachine;

use App\Enums\OrderStatus;
use App\Events\OrderCancelledEvent;
use App\Events\OrderDeliveredEvent;
use App\Listeners\SendOrderCancelledNotification;
use App\Listeners\SendOrderDeliveredNotification;
use App\Mail\OrderCancelledMail;
use App\Mail\OrderDeliveredMail;
use App\Models\Order;
use App\Models\ProductionLog;
use App\Services\ProductionWorkflowService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Characterization\Support\CapturesLogs;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\SendsMercadoPagoWebhooks;

/**
 * M-97: e-mails "pedido cancelado" e "pedido entregue" (decisão do Zocca em 2026-12-02).
 * Sem e-mail de cancelado quando o cartão foi recusado na tela do checkout (o cliente já viu o erro).
 */
#[Group('characterization')]
class OrderCancelledAndDeliveredMailTest extends CharacterizationTestCase
{
    use CapturesLogs;
    use SendsMercadoPagoWebhooks;

    protected bool $fakeQueue = false;

    private const CUSTOMER_EMAIL = 'cliente@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
    }

    private function workflow(): ProductionWorkflowService
    {
        return app(ProductionWorkflowService::class);
    }

    public function test_cancelamento_pelo_servico_manda_um_email_de_cancelado(): void
    {
        $order = Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create(['customer_email' => self::CUSTOMER_EMAIL]);

        $this->assertTrue($this->workflow()->transitionFrom($order, OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED, 'motivo interno'));

        Mail::assertSent(OrderCancelledMail::class, 1);
        Mail::assertSent(OrderCancelledMail::class, fn (OrderCancelledMail $m): bool => $m->hasTo(self::CUSTOMER_EMAIL));
        Mail::assertNotSent(OrderDeliveredMail::class);
    }

    public function test_webhook_com_pix_cancelado_manda_email_de_cancelado(): void
    {
        $order = Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create(['total_cents' => 10000, 'customer_email' => self::CUSTOMER_EMAIL]);
        $order->payments()->create(['provider' => 'mercadopago', 'method' => 'pix', 'external_id' => '555', 'status' => 'pending', 'http_status' => 201, 'order_status' => 'pending_payment']);
        $this->apiReturnsPayment(555, 'cancelled', $order);

        $this->postSignedWebhook('555')->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        Mail::assertSent(OrderCancelledMail::class, 1);
    }

    public function test_cartao_recusado_na_tela_do_checkout_cancela_sem_email(): void
    {
        $order = Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create(['total_cents' => 10000, 'customer_email' => self::CUSTOMER_EMAIL]);
        // O checkout respondeu 422 com a recusa: o cliente viu o erro na tela
        $order->payments()->create(['provider' => 'mercadopago', 'method' => 'credit_card', 'external_id' => '777', 'status' => 'rejected', 'status_detail' => 'cc_rejected_other_reason', 'http_status' => 422, 'order_status' => 'pending_payment']);
        $this->apiReturnsPayment(777, 'rejected', $order);

        $this->postSignedWebhook('777')->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_estorno_de_pedido_em_revisao_cancela_sem_email(): void
    {
        // Revisão de segurança: o cliente pagou (valor divergente) e foi estornado; "não recebemos a confirmação
        // do pagamento" seria falso
        $order = Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create(['total_cents' => 10000, 'customer_email' => self::CUSTOMER_EMAIL]);
        $order->payments()->create(['provider' => 'mercadopago', 'method' => 'pix', 'external_id' => '888', 'status' => 'approved', 'http_status' => 202, 'order_status' => 'pending_payment']);
        $order->productionLogs()->create([
            'previous_status' => 'pending_payment', 'new_status' => 'pending_payment', 'notes' => 'divergência',
            'code' => ProductionLog::CODE_PAYMENT_REVIEW, 'reference' => '888', 'is_internal' => true, 'created_at' => now(),
        ]);
        $this->apiReturnsPayment(888, 'refunded', $order);

        $this->postSignedWebhook('888')->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_pedido_pago_cancelado_nao_recebe_este_email(): void
    {
        // Nenhum caminho de produção cancela pedido pago (estorno é manual), mas a máquina permite in_queue → cancelled
        $order = Order::factory()->status(OrderStatus::IN_QUEUE)->create(['customer_email' => self::CUSTOMER_EMAIL, 'paid_at' => now()]);

        $this->assertTrue($this->workflow()->transitionFrom($order, OrderStatus::IN_QUEUE, OrderStatus::CANCELLED, 'teste'));

        Mail::assertNothingOutgoing();
    }

    public function test_listener_espera_60_segundos_na_fila(): void
    {
        $this->assertSame(60, (new SendOrderCancelledNotification)->delay);
    }

    public function test_entrega_pelo_servico_manda_um_email_de_entregue(): void
    {
        $order = Order::factory()->status(OrderStatus::SHIPPED)->create(['customer_email' => self::CUSTOMER_EMAIL]);

        $this->assertTrue($this->workflow()->transitionFrom($order, OrderStatus::SHIPPED, OrderStatus::DELIVERED, 'entregue'));

        Mail::assertSent(OrderDeliveredMail::class, 1);
        Mail::assertSent(OrderDeliveredMail::class, fn (OrderDeliveredMail $m): bool => $m->hasTo(self::CUSTOMER_EMAIL));
        Mail::assertNotSent(OrderCancelledMail::class);
    }

    public function test_transicao_recusada_nao_manda_email(): void
    {
        $paid = Order::factory()->status(OrderStatus::IN_QUEUE)->create(['customer_email' => self::CUSTOMER_EMAIL]);
        $notShipped = Order::factory()->status(OrderStatus::PRINTING)->create(['customer_email' => self::CUSTOMER_EMAIL]);

        $this->assertFalse($this->workflow()->transitionFrom($paid, OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED, 'tela antiga'));
        $this->assertFalse($this->workflow()->transitionFrom($notShipped, OrderStatus::SHIPPED, OrderStatus::DELIVERED, 'tela antiga'));

        Mail::assertNothingOutgoing();
    }

    public function test_outras_transicoes_nao_mandam_estes_emails(): void
    {
        $order = Order::factory()->status(OrderStatus::PRINTING)->create(['customer_email' => self::CUSTOMER_EMAIL]);

        $this->workflow()->transitionFrom($order, OrderStatus::PRINTING, OrderStatus::FINISHING_AND_PACKAGING, 'acabamento');

        Mail::assertNotSent(OrderCancelledMail::class);
        Mail::assertNotSent(OrderDeliveredMail::class);
    }

    public function test_textos_dos_emails(): void
    {
        $order = Order::factory()->create(['customer_name' => 'Ana Souza', 'customer_email' => self::CUSTOMER_EMAIL]);

        $cancelled = (new OrderCancelledMail($order))->render();
        $this->assertStringContainsString('Oi, Ana!', $cancelled);
        $this->assertStringContainsString("Seu pedido <strong style=\"color: #7C3AED;\">#{$order->order_number}</strong> foi cancelado porque não recebemos a confirmação do pagamento. Nenhuma peça foi impressa.", $cancelled);
        $this->assertStringContainsString('Ainda quer suas peças fofas? É só fazer um novo pedido na loja.', $cancelled);
        $this->assertStringContainsString('Se você pagou e recebeu este e-mail, responda esta mensagem com o número do pedido que a gente resolve com você.', $cancelled);
        // Ajuste 2 do Zocca: sem "nada foi cobrado"; e nenhuma promessa de estorno
        $this->assertStringNotContainsString('cobrado', $cancelled);
        $this->assertStringNotContainsString('estorno', $cancelled);
        $this->assertSame("Seu pedido MIMOO LAB #{$order->order_number} foi cancelado", (new OrderCancelledMail($order))->envelope()->subject);

        $delivered = (new OrderDeliveredMail($order))->render();
        $this->assertStringContainsString('Oi, Ana!', $delivered);
        $this->assertStringContainsString('foi entregue. Esperamos que você ame suas peças!', $delivered);
        $this->assertStringContainsString('Se alguma coisa não chegou certinha, responda este e-mail com fotos que a gente te ajuda.', $delivered);
        $this->assertSame("Sua peça MIMOO LAB #{$order->order_number} chegou! 💜", (new OrderDeliveredMail($order))->envelope()->subject);

        foreach ([$cancelled, $delivered] as $html) {
            $this->assertStringNotContainsString(self::CUSTOMER_EMAIL, $html);
            $this->assertStringNotContainsString((string) $order->customer_cpf, $html);
            $this->assertStringContainsString('href="'.rtrim((string) config('app.frontend_url'), '/'), $html);
        }
    }

    public function test_falha_do_envio_nao_quebra_a_transicao_nem_loga_email(): void
    {
        $order = Order::factory()->status(OrderStatus::SHIPPED)->create(['customer_email' => self::CUSTOMER_EMAIL]);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 <'.self::CUSTOMER_EMAIL.'> rejeitado'));
        $this->captureLogs();

        $this->assertTrue($this->workflow()->transitionFrom($order, OrderStatus::SHIPPED, OrderStatus::DELIVERED, 'entregue'));

        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
        $this->assertNotEmpty($this->logsAtLevels(['error']));
        foreach ($this->capturedLogs as $log) {
            /** @var MessageLogged $log */
            $this->assertStringNotContainsString(self::CUSTOMER_EMAIL, $log->message.' '.json_encode($log->context));
        }
    }

    public function test_falha_definitiva_loga_so_numero_do_pedido_e_classe(): void
    {
        $order = Order::factory()->create(['customer_email' => self::CUSTOMER_EMAIL]);
        $smtpError = new RuntimeException('550 5.1.1 <'.self::CUSTOMER_EMAIL.'>: Recipient address rejected');
        $this->captureLogs();

        (new SendOrderCancelledNotification)->failed(new OrderCancelledEvent($order), $smtpError);
        (new SendOrderDeliveredNotification)->failed(new OrderDeliveredEvent($order), $smtpError);

        $errors = $this->logsAtLevels(['error']);
        $this->assertCount(2, $errors);
        foreach ($errors as $error) {
            $this->assertSame(['order_number' => $order->order_number, 'exception' => RuntimeException::class], $error->context);
        }
    }
}
