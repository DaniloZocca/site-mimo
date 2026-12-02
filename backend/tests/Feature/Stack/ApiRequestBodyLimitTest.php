<?php

declare(strict_types=1);

namespace Tests\Feature\Stack;

use App\Http\Middleware\LimitApiRequestBody;
use App\Models\Order;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Characterization\Support\BuildsCheckoutPayload;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\FakeMercadoPagoHttpClient;

/**
 * M-81: as rotas /api/* recusam corpo acima de 128 KB com 413 `payload_too_large`, antes de o JSON ser
 * decodificado (antes, até 55 MB eram decodificados e validados até o 422). O painel segue com o post_max_size.
 */
class ApiRequestBodyLimitTest extends CharacterizationTestCase
{
    use BuildsCheckoutPayload;

    private const LIMIT = LimitApiRequestBody::MAX_API_BODY_BYTES;

    /**
     * JSON válido com exatamente $bytes bytes: um campo de texto que nenhuma rota usa, preenchido até o tamanho.
     */
    private function jsonOfSize(int $bytes): string
    {
        $empty = json_encode(['x' => '']);
        $json = json_encode(['x' => str_repeat('a', $bytes - strlen($empty))]);
        $this->assertSame($bytes, strlen($json));

        return $json;
    }

    /**
     * @param  array<string, string>  $server
     */
    private function postRaw(string $uri, string $content, array $server = []): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            ...$server,
        ], $content);
    }

    private function assertPayloadTooLarge(TestResponse $response): void
    {
        $response->assertStatus(413)->assertExactJson([
            'code' => 'payload_too_large',
            'message' => LimitApiRequestBody::MESSAGE,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function apiRoutes(): array
    {
        return [
            'checkout' => ['/api/checkout'],
            'frete' => ['/api/shipping/calculate'],
            'rastreio' => ['/api/orders/track'],
            'webhook do Mercado Pago' => ['/api/webhooks/mercadopago'],
            'conta: cadastro' => ['/api/conta/register'],
            'conta: entrar' => ['/api/conta/login'],
            'conta: esqueci a senha' => ['/api/conta/forgot-password'],
            'conta: nova senha' => ['/api/conta/reset-password'],
        ];
    }

    #[DataProvider('apiRoutes')]
    public function test_corpo_acima_do_limite_responde_413_em_toda_rota_da_api(string $uri): void
    {
        $content = $this->jsonOfSize(self::LIMIT + 1);

        $this->assertPayloadTooLarge($this->postRaw($uri, $content, ['CONTENT_LENGTH' => (string) strlen($content)]));
        $this->assertSame(0, Order::count());
        $this->assertSame([], $this->mpHttp->requests);
    }

    #[DataProvider('apiRoutes')]
    public function test_corpo_acima_do_limite_sem_content_length_tambem_responde_413(string $uri): void
    {
        $this->assertPayloadTooLarge($this->postRaw($uri, $this->jsonOfSize(self::LIMIT + 1)));
    }

    public function test_content_length_acima_do_limite_recusa_pelo_cabecalho_sem_depender_do_corpo(): void
    {
        $this->assertPayloadTooLarge(
            $this->postRaw('/api/checkout', '{}', ['CONTENT_LENGTH' => (string) (self::LIMIT + 1)])
        );
    }

    public function test_corpo_de_55_mb_e_recusado_antes_de_ser_decodificado(): void
    {
        $content = $this->jsonOfSize(55 * 1024 * 1024 - 1024);

        $start = hrtime(true);
        $response = $this->postRaw('/api/checkout', $content, ['CONTENT_LENGTH' => (string) strlen($content)]);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $this->assertPayloadTooLarge($response);
        $this->assertLessThan(1000, $elapsedMs, 'O 413 deve sair sem decodificar o JSON.');
    }

    public function test_corpo_exatamente_no_limite_segue_para_a_validacao(): void
    {
        $content = $this->jsonOfSize(self::LIMIT);

        $this->postRaw('/api/checkout', $content, ['CONTENT_LENGTH' => (string) strlen($content)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.name', 'items']);
    }

    public function test_resposta_413_leva_o_cors_para_a_loja_conseguir_ler_a_mensagem(): void
    {
        config(['cors.allowed_origins' => ['https://mimoolab.com.br']]);

        $response = $this->postRaw('/api/checkout', $this->jsonOfSize(self::LIMIT + 1), ['HTTP_ORIGIN' => 'https://mimoolab.com.br']);

        $this->assertPayloadTooLarge($response);
        $response->assertHeader('Access-Control-Allow-Origin', 'https://mimoolab.com.br');
    }

    public function test_pior_caso_real_do_checkout_cabe_com_folga_e_cria_o_pedido(): void
    {
        ['product' => $product, 'color' => $color, 'size' => $size] = $this->catalogItem(sizeModifierCents: 500);
        $this->mpHttp->pushJson(FakeMercadoPagoHttpClient::payment(9050, 'pending', statusDetail: 'pending_waiting_transfer'));

        // Tudo no tamanho máximo que a validação aceita, só com emoji (4 bytes cada), e os nós extras que a loja
        // manda (`shipping_address`, `service_name`, campos de cartão), como em CheckoutModal.jsx.
        $emoji = fn (int $count): string => str_repeat('😀', $count);
        $address = [
            'street' => $emoji(150), 'number' => $emoji(30), 'complement' => $emoji(100),
            'neighborhood' => $emoji(100), 'city' => $emoji(100), 'state' => 'SP',
        ];
        $payload = $this->checkoutPayload(
            array_fill(0, 50, $this->itemPayload($product, $color, $size, quantity: 50)),
            'pix',
            null,
            [
                'customer' => ['name' => $emoji(150)],
                'shipping' => [...$address, 'service_name' => $emoji(60)],
            ],
        );
        $payload['shipping_address'] = ['cep' => '01001000', ...$address];
        $payload['payment_method'] = 'pix';
        $payload['card_token'] = str_repeat('x', 64);
        $payload['installments'] = 12;

        $size = strlen((string) json_encode($payload));
        $this->assertGreaterThan(15_000, $size);
        $this->assertLessThan(self::LIMIT / 4, $size, 'O limite deve ter pelo menos 4× de folga sobre o pior caso real.');

        $this->postJson('/api/checkout', $payload)->assertStatus(201);
        $this->assertSame(50, Order::sole()->items()->count());
    }

    public function test_lixo_dentro_das_50_linhas_ate_o_limite_chega_ao_422_rapido(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        ['product' => $product, 'color' => $color] = $this->catalogItem();
        $payload = $this->checkoutPayload(array_fill(0, 50, $this->itemPayload($product, $color)), 'pix', null);
        $payload['customer']['name'] = '';

        // Chaves extras curtas em todas as linhas (o formato mais caro para a validação de `items.*`), até
        // encostar no limite.
        $round = 0;
        while (true) {
            $next = $payload;
            foreach ($next['items'] as $i => $item) {
                for ($j = 0; $j < 10; $j++) {
                    $next['items'][$i]["k{$round}_{$j}"] = 1;
                }
            }
            if (strlen((string) json_encode($next)) > self::LIMIT) {
                break;
            }
            $payload = $next;
            $round++;
        }
        $this->assertGreaterThan(self::LIMIT - 10_000, strlen((string) json_encode($payload)));

        $start = hrtime(true);
        $response = $this->postJson('/api/checkout', $payload);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $response->assertStatus(422)->assertJsonValidationErrors(['customer.name']);
        $this->assertSame(0, Order::count());
        // Teto folgado (medido ~50 ms) para não ficar instável no CI; o ponto é não voltar aos segundos de antes.
        $this->assertLessThan(1000, $elapsedMs);
    }

    public function test_rotas_fora_da_api_continuam_so_com_o_limite_do_php(): void
    {
        $content = $this->jsonOfSize(self::LIMIT * 4);

        $response = $this->postRaw('/livewire/upload-file', $content, ['CONTENT_LENGTH' => (string) strlen($content)]);

        $this->assertNotSame(413, $response->getStatusCode());
    }
}
