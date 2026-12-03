<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * M-97 (PR D): antes do "Cancelar Pedido" do painel, cancela no Mercado Pago o que o cliente ainda poderia pagar
 * (o QR code do PIX deixa de valer), para ninguém pagar um pedido já cancelado.
 *
 * Fail-closed (decisão do Zocca em 2026-12-02): se o Mercado Pago mostrar um pagamento aprovado, um status que
 * não dá para cancelar (estornado, em disputa...), não responder ou não cancelar, o pedido NÃO é cancelado e o
 * operador vê o motivo. Pagamentos do pedido: os external_id gravados em order_payments mais a busca pelo número
 * do pedido (num timeout do checkout a cobrança pode existir sem ter sido gravada). Consulta todos antes de
 * cancelar qualquer um. Pedido sem cobrança gravada e criado há menos de 30 min não é cancelado (checkout em
 * andamento). Fora de qualquer transação (regra 4).
 */
class PanelOrderPaymentCanceller
{
    /** Pagamentos que ainda podem ser pagos e o Mercado Pago aceita cancelar. */
    private const OPEN_STATUSES = ['pending', 'in_process', 'authorized'];

    /** Pagamentos que já não cobram nada: não seguram o cancelamento. */
    private const CLOSED_STATUSES = ['rejected', 'cancelled'];

    /** Pedido sem cobrança gravada mais novo que isto: o checkout pode estar em andamento. */
    public const RECENT_ORDER_MINUTES = 30;

    public const MESSAGE_TOO_RECENT = 'Este pedido foi criado há menos de 30 minutos e o pagamento pode ainda estar sendo gerado no Mercado Pago. Ele não foi cancelado: tente de novo daqui a pouco.';

    public const MESSAGE_UNREACHABLE = 'Não consegui consultar o Mercado Pago agora. O pedido não foi cancelado: tente de novo em alguns minutos.';

    public const MESSAGE_APPROVED = 'O Mercado Pago mostra um pagamento aprovado para este pedido. Ele não foi cancelado: confira no Mercado Pago.';

    public const MESSAGE_CANCEL_FAILED = 'O Mercado Pago não cancelou o pagamento pendente deste pedido. Ele não foi cancelado: tente de novo em alguns minutos ou confira no Mercado Pago.';

    public function __construct(
        private readonly MercadoPagoService $mercadoPago,
    ) {}

    /**
     * @return string|null null = pode cancelar o pedido; texto = motivo para o operador (pedido não cancelado)
     */
    public function cancelOpenPayments(Order $order): ?string
    {
        $recorded = $order->payments()
            ->whereNotNull('external_id')
            ->where('external_id', '!=', '')
            ->pluck('external_id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        // Sem nenhuma cobrança gravada, o checkout pode estar em andamento (a linha só é gravada depois da
        // resposta do Mercado Pago) ou a cobrança de um timeout pode ainda não aparecer na busca
        if ($recorded === [] && $order->created_at !== null && $order->created_at->gt(now()->subMinutes(self::RECENT_ORDER_MINUTES))) {
            return self::MESSAGE_TOO_RECENT;
        }

        // Sempre busca também pelo número do pedido: pega uma cobrança que nunca chegou a ser gravada
        $found = $this->mercadoPago->searchPaymentIdsByExternalReference($order->order_number);

        if ($found === null) {
            return self::MESSAGE_UNREACHABLE;
        }

        $paymentIds = array_values(array_unique([...$recorded, ...$found]));

        // 1ª passada: consulta tudo antes de cancelar qualquer coisa (aprovado em um = nada é mexido)
        $toCancel = [];
        foreach ($paymentIds as $paymentId) {
            $payment = $this->mercadoPago->getPayment($paymentId);

            if ($payment === null) {
                return self::MESSAGE_UNREACHABLE;
            }

            $status = (string) ($payment['status'] ?? '');

            if (in_array($status, self::CLOSED_STATUSES, true)) {
                continue;
            }

            if ($status === 'approved') {
                $this->warn('aprovado', $order, $paymentId, $status);

                return self::MESSAGE_APPROVED;
            }

            if (! in_array($status, self::OPEN_STATUSES, true)) {
                $this->warn('status_nao_cancelavel', $order, $paymentId, $status);

                return self::unexpectedStatusMessage($status);
            }

            $toCancel[] = $paymentId;
        }

        // 2ª passada: cancela os pendentes
        $cancelled = 0;
        foreach ($toCancel as $paymentId) {
            $after = $this->mercadoPago->cancelPayment($paymentId);

            if ($after !== 'cancelled') {
                $this->warn('cancelamento_recusado', $order, $paymentId, $after ?? 'erro');

                return $cancelled === 0
                    ? self::MESSAGE_CANCEL_FAILED
                    : self::MESSAGE_CANCEL_FAILED." Atenção: {$cancelled} pagamento(s) pendente(s) deste pedido já foram cancelados no Mercado Pago.";
            }

            $cancelled++;
            Log::info('Pagamento pendente cancelado no Mercado Pago antes do cancelamento pelo painel.', [
                'order_number' => $order->order_number,
                'payment_id' => $paymentId,
            ]);
        }

        return null;
    }

    public static function unexpectedStatusMessage(string $status): string
    {
        // O status vem do Mercado Pago: só letras e _ (ex.: refunded, charged_back, in_mediation)
        $status = (string) preg_replace('/[^a-z_]/', '', strtolower($status));

        return "O Mercado Pago mostra um pagamento com status \"{$status}\" para este pedido. Ele não foi cancelado: confira no Mercado Pago.";
    }

    private function warn(string $reason, Order $order, string $paymentId, string $status): void
    {
        Log::warning('Cancelamento pelo painel recusado pelo status do pagamento no Mercado Pago.', [
            'order_number' => $order->order_number,
            'payment_id' => $paymentId,
            'reason' => $reason,
            'payment_status' => (string) preg_replace('/[^a-z_]/', '', strtolower($status)),
        ]);
    }
}
