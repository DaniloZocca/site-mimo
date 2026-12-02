<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Http\Controllers\Api\MercadoPagoWebhookController;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Characterization\Support\SendsMercadoPagoWebhooks;

/**
 * M-100 (S10): o webhook do Mercado Pago tem limite de 120 chamadas por minuto por IP (o 429 faz o Mercado
 * Pago reenviar depois) e o log de avisos recusados tem linha de tamanho fixo e teto de 20 linhas por minuto,
 * para um robô com assinaturas falsas não encher o disco.
 */
class WebhookRateLimitTest extends CharacterizationTestCase
{
    use SendsMercadoPagoWebhooks;

    private const ROBOT_IP = '203.0.113.10';

    private const MERCADO_PAGO_IP = '198.51.100.20';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    /**
     * @return list<MessageLogged>
     */
    private function warningsContaining(string $text): array
    {
        return array_values(array_filter(
            $this->logged,
            fn (MessageLogged $e): bool => $e->level === 'warning' && str_contains($e->message, $text)
        ));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $body
     */
    private function postFrom(string $ip, string $dataId, array $headers = [], ?array $body = null): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postWebhook($dataId, $headers, $body);
    }

    /**
     * @return array<string, string>
     */
    private function fakeSignature(): array
    {
        return ['x-signature' => 'ts='.time().',v1='.str_repeat('0', 64), 'x-request-id' => 'req-falso'];
    }

    public function test_120_chamadas_por_minuto_do_mesmo_ip_passam_e_a_121a_recebe_429(): void
    {
        foreach (range(1, 120) as $i) {
            $this->postFrom(self::ROBOT_IP, (string) $i, $this->fakeSignature())->assertStatus(401);
        }

        $this->postFrom(self::ROBOT_IP, '121', $this->fakeSignature())
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        // Passado o minuto, o mesmo IP volta a ser atendido.
        $this->travel(61)->seconds();
        $this->postFrom(self::ROBOT_IP, '122', $this->fakeSignature())->assertStatus(401);
    }

    public function test_aviso_valido_de_outro_ip_passa_mesmo_com_o_robo_no_limite(): void
    {
        foreach (range(1, 121) as $i) {
            $this->postFrom(self::ROBOT_IP, (string) $i, $this->fakeSignature());
        }

        // Evento que não é de pagamento: assinatura válida chega ao fim do controller sem consultar o gateway.
        $this->postFrom(self::MERCADO_PAGO_IP, '999', $this->signedHeaders('999'), $this->webhookBody('999', 'merchant_order', 'merchant_order.updated'))
            ->assertOk()
            ->assertExactJson(['message' => 'Evento ignorado (não é pagamento direto)']);
    }

    public function test_recusa_com_id_enorme_grava_linha_curta_sem_o_id_inteiro(): void
    {
        $hugeId = str_repeat('9', 100_000);

        $this->postFrom(self::ROBOT_IP, $hugeId, $this->fakeSignature())->assertStatus(401);

        $lines = $this->warningsContaining('Assinatura HMAC inválida');
        $this->assertCount(1, $lines);
        $context = $lines[0]->context;
        $this->assertLessThan(1024, strlen($lines[0]->message.json_encode($context)));
        $this->assertArrayNotHasKey('manifest', $context);
        $this->assertSame(self::ROBOT_IP, $context['ip']);
        $this->assertStringStartsWith(str_repeat('9', 64), $context['data_id']);
        $this->assertLessThanOrEqual(67, mb_strlen($context['data_id']));
    }

    public function test_formato_invalido_corta_o_cabecalho_no_log(): void
    {
        $this->postFrom(self::ROBOT_IP, '1', ['x-signature' => str_repeat('x', 4000), 'x-request-id' => 'r'])->assertStatus(401);

        $lines = $this->warningsContaining('Formato inválido');
        $this->assertCount(1, $lines);
        $this->assertLessThan(1024, strlen(json_encode($lines[0]->context)));
    }

    public function test_no_maximo_20_linhas_de_recusa_por_minuto_somando_os_ips(): void
    {
        foreach (range(1, 30) as $i) {
            $ip = '203.0.113.'.(1 + $i % 3);
            $this->postFrom($ip, (string) $i, $this->fakeSignature())->assertStatus(401);
        }

        $this->assertSame(20, MercadoPagoWebhookController::REJECTION_LOG_LINES_PER_MINUTE);
        $this->assertCount(20, $this->warningsContaining('Assinatura HMAC inválida'));
        $this->assertCount(1, $this->warningsContaining('as próximas deste minuto não vão para o log'));
        $this->assertCount(21, $this->logged);

        // No minuto seguinte, a recusa volta a ir para o log.
        $this->travel(61)->seconds();
        $this->postFrom(self::ROBOT_IP, '31', $this->fakeSignature())->assertStatus(401);
        $this->assertCount(21, $this->warningsContaining('Assinatura HMAC inválida'));
    }
}
