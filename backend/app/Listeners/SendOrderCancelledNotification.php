<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderCancelledEvent;
use App\Mail\OrderCancelledMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * M-97: e-mail "pedido cancelado" ("não recebemos a confirmação do pagamento"). Não sai quando:
 * - o cartão foi recusado na tela do checkout (resposta 422 com a recusa): o cliente já viu o erro e costuma
 *   tentar de novo, em outro pedido;
 * - o pedido tem pagamento (paid_at) ou passou por "Pagamento em revisão" (ex.: estorno pelo Mercado Pago):
 *   o texto seria falso, e esse caso é tratado à mão com o cliente.
 */
class SendOrderCancelledNotification implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public int $tries = 3;

    /**
     * Backoff exponencial: 30s, 2min, 5min.
     */
    public array $backoff = [30, 120, 300];

    /**
     * Espera 60 s antes de rodar: o webhook `rejected` pode chegar antes de o checkout gravar a linha de
     * order_payments com a recusa mostrada na tela (sem a linha, o e-mail sairia).
     */
    public int $delay = 60;

    public function handle(OrderCancelledEvent $event): void
    {
        $order = $event->order;

        $rejectedOnCheckoutScreen = $order->payments()
            ->where('status', 'rejected')
            ->where('http_status', 422)
            ->exists();

        if ($order->paid_at !== null || $order->isInPaymentReview()) {
            Log::info('E-mail de pedido cancelado não enviado: pedido com pagamento ou em revisão (tratar à mão).', [
                'order_number' => $order->order_number,
            ]);

            return;
        }

        if ($rejectedOnCheckoutScreen) {
            Log::info('E-mail de pedido cancelado não enviado: cartão recusado na tela do checkout.', [
                'order_number' => $order->order_number,
            ]);

            return;
        }

        if (! $order->customer_email) {
            Log::warning('E-mail de pedido cancelado abortado: e-mail do cliente não encontrado.', [
                'order_number' => $order->order_number,
            ]);

            return;
        }

        // Envia aqui (o listener já roda na fila): tries/backoff/failed() deste listener cobrem o SMTP.
        Mail::to($order->customer_email)->sendNow(new OrderCancelledMail($order));

        Log::info('E-mail de pedido cancelado enviado.', [
            'order_number' => $order->order_number,
        ]);
    }

    public function failed(OrderCancelledEvent $event, Throwable $exception): void
    {
        Log::error('FALHA: e-mail de pedido cancelado não pôde ser entregue.', [
            'order_number' => $event->order->order_number,
            'exception' => $exception::class,
        ]);
    }
}
