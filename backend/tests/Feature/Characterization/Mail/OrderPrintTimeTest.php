<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\Mail;

use App\Mail\OrderConfirmedMail;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\BuildsCheckoutPayload;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\FakeMercadoPagoHttpClient;

/**
 * M-97: o e-mail de confirmação mostra a soma do tempo de impressão cadastrado no painel (gravado no item na
 * hora da compra) × quantidade, arredondada para cima em horas, em vez do "4 horas" fixo.
 */
#[Group('characterization')]
class OrderPrintTimeTest extends CharacterizationTestCase
{
    use BuildsCheckoutPayload;

    /**
     * @param  list<array{0: ?string, 1: int}>  $items  [tempo por unidade, quantidade]
     */
    private function orderWith(array $items): Order
    {
        $order = Order::factory()->create();
        foreach ($items as [$hours, $quantity]) {
            OrderItem::factory()->for($order)->create(['print_time_hours_snapshot' => $hours, 'quantity' => $quantity]);
        }

        return $order->fresh();
    }

    private function html(Order $order): string
    {
        return (new OrderConfirmedMail($order))->render();
    }

    public function test_soma_tempo_vezes_quantidade_e_arredonda_para_cima(): void
    {
        // 2 × 1,5 h + 1 × 3 h = 6 h
        $order = $this->orderWith([['1.50', 2], ['3.00', 1]]);
        $this->assertSame(6, OrderConfirmedMail::printTimeHours($order));
        $this->assertStringContainsString('Cerca de <strong>6 horas</strong> de impressão.', $this->html($order));

        // 1 × 2,25 h + 1 × 0,5 h = 2,75 h → 3 h
        $this->assertSame(3, OrderConfirmedMail::printTimeHours($this->orderWith([['2.25', 1], ['0.50', 1]])));
        // 3 × 0,34 h = 1,02 h → 2 h
        $this->assertSame(2, OrderConfirmedMail::printTimeHours($this->orderWith([['0.34', 3]])));
    }

    public function test_menos_de_uma_hora_e_uma_hora_no_singular(): void
    {
        $lessThanOne = $this->orderWith([['0.50', 1]]);
        $this->assertSame(0, OrderConfirmedMail::printTimeHours($lessThanOne));
        $this->assertStringContainsString('Menos de <strong>1 hora</strong> de impressão.', $this->html($lessThanOne));

        $one = $this->orderWith([['1.00', 1]]);
        $this->assertSame(1, OrderConfirmedMail::printTimeHours($one));
        $this->assertStringContainsString('Cerca de <strong>1 hora</strong> de impressão.', $this->html($one));
    }

    public function test_nunca_mostra_o_4_horas_fixo(): void
    {
        $html = $this->html($this->orderWith([['10.00', 1]]));

        $this->assertStringContainsString('Cerca de <strong>10 horas</strong> de impressão.', $html);
        $this->assertStringNotContainsString('4 horas', $html);
    }

    public function test_pedido_antigo_sem_tempo_gravado_nao_mostra_a_caixa(): void
    {
        $order = $this->orderWith([['2.00', 1], [null, 1]]);

        $this->assertNull(OrderConfirmedMail::printTimeHours($order));
        $html = $this->html($order);
        $this->assertStringNotContainsString('Tempo aproximado de impressão', $html);
        $this->assertStringNotContainsString('horas</strong> de impressão', $html);
        $this->assertStringContainsString($order->order_number, $html);
    }

    public function test_tempo_zero_nao_mostra_a_caixa(): void
    {
        $this->assertNull(OrderConfirmedMail::printTimeHours($this->orderWith([['0.00', 2]])));
    }

    public function test_checkout_grava_o_tempo_do_produto_no_item_e_mudar_o_produto_depois_nao_muda_o_email(): void
    {
        ['product' => $product, 'color' => $color] = $this->catalogItem(['estimated_print_time_hours' => 1.5]);
        $this->mpHttp->pushJson(FakeMercadoPagoHttpClient::payment(1, 'approved'));

        $this->postJson('/api/checkout', $this->checkoutPayload([$this->itemPayload($product, $color, null, 3)], 'credit_card'))
            ->assertStatus(201);

        $order = Order::sole();
        $this->assertSame('1.50', $order->items()->sole()->print_time_hours_snapshot);
        // 3 × 1,5 h = 4,5 h → 5 h
        $this->assertSame(5, OrderConfirmedMail::printTimeHours($order->fresh()));

        // Regra 9: editar o tempo no painel não muda o pedido já feito
        $product->update(['estimated_print_time_hours' => 20]);
        $this->assertSame('1.50', $order->items()->sole()->fresh()->print_time_hours_snapshot);
        $this->assertStringContainsString('Cerca de <strong>5 horas</strong> de impressão.', $this->html($order->fresh()));
    }

    public function test_coluna_nova_e_nula_para_os_itens_que_ja_existiam(): void
    {
        $this->assertTrue(Schema::hasColumn('order_items', 'print_time_hours_snapshot'));

        $order = Order::factory()->create();
        $item = OrderItem::factory()->for($order)->create();
        DB::table('order_items')->where('id', $item->id)->update(['print_time_hours_snapshot' => null]);

        $this->assertNull($item->fresh()->print_time_hours_snapshot);
    }
}
