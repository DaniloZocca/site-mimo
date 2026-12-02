<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderDeliveredEvent;
use App\Mail\OrderDeliveredMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * M-97: e-mail "pedido entregue".
 */
class SendOrderDeliveredNotification implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public int $tries = 3;

    /**
     * Backoff exponencial: 30s, 2min, 5min.
     */
    public array $backoff = [30, 120, 300];

    public function handle(OrderDeliveredEvent $event): void
    {
        $order = $event->order;

        if (! $order->customer_email) {
            Log::warning('E-mail de pedido entregue abortado: e-mail do cliente não encontrado.', [
                'order_number' => $order->order_number,
            ]);

            return;
        }

        // Envia aqui (o listener já roda na fila): tries/backoff/failed() deste listener cobrem o SMTP.
        Mail::to($order->customer_email)->sendNow(new OrderDeliveredMail($order));

        Log::info('E-mail de pedido entregue enviado.', [
            'order_number' => $order->order_number,
        ]);
    }

    public function failed(OrderDeliveredEvent $event, Throwable $exception): void
    {
        Log::error('FALHA: e-mail de pedido entregue não pôde ser entregue.', [
            'order_number' => $event->order->order_number,
            'exception' => $exception::class,
        ]);
    }
}
