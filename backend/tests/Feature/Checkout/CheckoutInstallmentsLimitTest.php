<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Events\OrderPaid;
use App\Events\OrderPaidEvent;
use App\Models\Order;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Characterization\Support\BuildsCheckoutPayload;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\FakeMercadoPagoHttpClient;

/**
 * M-06 (S11 da auditoria de 2026-11-27): o servidor aceita no máximo o mesmo teto do formulário do cartão
 * (`CreditCardPaymentStep.jsx`, `maxInstallments`); quem chamasse a API direto não escolhe mais parcelas que a loja.
 * M-82 (Zocca, 2026-12-01): o teto passou de 6 para 12. A conta do Mercado Pago é "parcelado cliente": o juro de
 * 2x em diante é do cliente, não da loja.
 */
class CheckoutInstallmentsLimitTest extends CharacterizationTestCase
{
    use BuildsCheckoutPayload;

    private const LIMIT_MESSAGE = 'O parcelamento no cartão vai até 12x.';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([OrderPaid::class, OrderPaidEvent::class]);
    }

    public function test_cartao_com_13_parcelas_responde_422_sem_pedido_e_sem_chamar_o_mercado_pago(): void
    {
        ['payload' => $payload] = $this->simpleCheckout('credit_card');
        $payload['payment']['installments'] = 13;

        $this->postJson('/api/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonPath('errors', ['payment.installments' => [self::LIMIT_MESSAGE]])
            ->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertSame(0, Order::count());
        $this->assertSame([], $this->mpHttp->requests);
    }

    public function test_cartao_com_18_parcelas_tambem_e_recusado(): void
    {
        ['payload' => $payload] = $this->simpleCheckout('credit_card');
        $payload['payment']['installments'] = 18;

        $response = $this->postJson('/api/checkout', $payload)->assertStatus(422);

        $this->assertSame([self::LIMIT_MESSAGE], $response->json('errors')['payment.installments'] ?? null);
        $this->assertSame([], $this->mpHttp->requests);
    }

    public function test_cartao_com_12_parcelas_e_aprovado_e_o_mercado_pago_recebe_12(): void
    {
        ['payload' => $payload] = $this->simpleCheckout('credit_card');
        $payload['payment']['installments'] = 12;
        $this->mpHttp->pushJson(FakeMercadoPagoHttpClient::payment(7006, 'approved'));

        $this->postJson('/api/checkout', $payload)->assertStatus(201);

        $this->assertSame(12, $this->mpHttp->lastPayload()['installments'] ?? null);
        $this->assertSame(1, Order::count());
    }

    public function test_cartao_com_0_parcelas_continua_recusado(): void
    {
        ['payload' => $payload] = $this->simpleCheckout('credit_card');
        $payload['payment']['installments'] = 0;

        $this->postJson('/api/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment.installments']);

        $this->assertSame([], $this->mpHttp->requests);
    }
}
