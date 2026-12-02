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
 * M-97: e-mail "pedido cancelado". Não sai quando o cartão foi recusado na tela do checkout (a resposta do
 * checkout foi 422 com a recusa): o cliente já viu o erro e costuma tentar de novo, em outro pedido.
 */
class SendOrderCancelledNotification implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public int $tries = 3;

    /**
     * Backoff exponencial: 30s, 2min, 5min.
     */
    public array $backoff = [30, 120, 300];

    public function handle(OrderCancelledEvent $event): void
    {
        $order = $event->order;

        $rejectedOnCheckoutScreen = $order->payments()
            ->where('status', 'rejected')
            ->where('http_status', 422)
            ->exists();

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
