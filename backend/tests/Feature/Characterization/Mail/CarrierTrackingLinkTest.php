<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\Mail;

use App\Enums\OrderStatus;
use App\Mail\OrderShippedMail;
use App\Models\Order;
use App\Models\OrderItem;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;

/**
 * M-95: o botão de rastreio do e-mail de envio abre o Melhor Rastreio (Melhor Envio),
 * que acha o pacote pelo código de qualquer transportadora (Correios, Jadlog, Loggi).
 */
#[Group('characterization')]
class CarrierTrackingLinkTest extends CharacterizationTestCase
{
    public function test_botao_de_rastreio_abre_o_melhor_rastreio_com_o_codigo(): void
    {
        foreach (['BR123456789BR', '18136500073443'] as $code) {
            $order = Order::factory()->status(OrderStatus::SHIPPED)->create(['carrier_tracking_code' => $code]);
            OrderItem::factory()->for($order)->create();

            $html = (new OrderShippedMail($order))->render();

            $this->assertStringContainsString("href=\"https://www.melhorrastreio.com.br/rastreio/{$code}\"", $html, $code);
            $this->assertStringContainsString('Rastrear meu pacote', $html, $code);
            $this->assertStringNotContainsString('rastreamento.correios.com.br', $html, $code);
        }
    }

    public function test_codigo_com_espaco_ou_barra_vai_codificado_no_link(): void
    {
        $order = Order::factory()->status(OrderStatus::SHIPPED)->create(['carrier_tracking_code' => ' AB 12/3 ']);
        OrderItem::factory()->for($order)->create();

        $html = (new OrderShippedMail($order))->render();

        $this->assertStringContainsString('href="https://www.melhorrastreio.com.br/rastreio/AB%2012%2F3"', $html);
    }

    public function test_sem_codigo_nao_mostra_o_botao_de_rastreio(): void
    {
        $order = Order::factory()->status(OrderStatus::SHIPPED)->create(['carrier_tracking_code' => null]);
        OrderItem::factory()->for($order)->create();

        $html = (new OrderShippedMail($order))->render();

        $this->assertStringNotContainsString('melhorrastreio.com.br', $html);
        $this->assertStringNotContainsString('Rastrear meu pacote', $html);
    }
}
