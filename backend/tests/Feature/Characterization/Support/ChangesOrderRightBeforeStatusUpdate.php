<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\Support;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Simula outro processo (webhook, outra aba do painel) gravando no pedido entre a última leitura do painel e o
 * UPDATE condicional do `ProductionWorkflowService::transitionFrom()`.
 *
 * A partir do Filament 3.3.59 a ação montada relê o registro mais de uma vez ao ser chamada (correção de
 * segurança "Mounted action authorization can be bypassed"); com a mudança disparada depois da primeira leitura,
 * a segunda já esconde o botão e o UPDATE nem acontece. Disparar logo antes do UPDATE do status cobre a janela de
 * corrida que sobra, qualquer que seja o número de leituras do Filament.
 */
trait ChangesOrderRightBeforeStatusUpdate
{
    protected function changeOrderRightBeforeStatusUpdate(Order $order, callable $change): void
    {
        $armed = true;

        DB::beforeExecuting(function (string $query, array $bindings) use (&$armed, $order, $change): void {
            $sql = str_replace(['"', '`'], '', strtolower($query));
            if (! $armed
                || ! str_starts_with($sql, 'update orders set')
                || ! str_contains($sql, 'status')
                || ! in_array($order->getKey(), $bindings, true)) {
                return;
            }

            $armed = false;
            $change();
        });
    }
}
