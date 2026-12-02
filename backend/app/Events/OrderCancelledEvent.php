<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * M-97: disparado pelo ProductionWorkflowService depois do commit, quando o pedido vai para `cancelled`.
 */
class OrderCancelledEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Order $order,
    ) {}
}
