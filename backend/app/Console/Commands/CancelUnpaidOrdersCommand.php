<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UnpaidOrderAutoCanceller;
use Illuminate\Console\Command;

/**
 * M-97: cancela pedido não pago há mais de 1 dia (regras em UnpaidOrderAutoCanceller). O agendamento de hora
 * em hora (routes/console.php) só roda com MIMOO_AUTO_CANCEL_ENABLED=true. O --dry-run só lista.
 */
class CancelUnpaidOrdersCommand extends Command
{
    protected $signature = 'mimoo:cancelar-pedidos-nao-pagos {--dry-run : Só lista o que faria, sem cancelar nada}';

    protected $description = 'Cancela pedidos não pagos há mais de 1 dia, depois de conferir no Mercado Pago';

    private const LABELS = [
        UnpaidOrderAutoCanceller::DECISION_CANCEL => 'seria cancelado',
        UnpaidOrderAutoCanceller::DECISION_APPROVED => 'NÃO cancela: Mercado Pago diz aprovado (verificar)',
        UnpaidOrderAutoCanceller::DECISION_PENDING_NOT_EXPIRED => 'NÃO cancela: pagamento ainda no prazo',
        UnpaidOrderAutoCanceller::DECISION_PENDING_NO_EXPIRATION => 'NÃO cancela: pagamento em andamento sem vencimento (verificar)',
        UnpaidOrderAutoCanceller::DECISION_LOOKUP_FAILED => 'NÃO cancela: consulta ao Mercado Pago falhou',
    ];

    public function handle(UnpaidOrderAutoCanceller $canceller): int
    {
        if ($this->option('dry-run')) {
            $rows = $canceller->preview();

            if ($rows === []) {
                $this->info('Nenhum pedido não pago com mais de 1 dia.');

                return self::SUCCESS;
            }

            $this->table(
                ['Pedido', 'Criado há (horas)', 'O que aconteceria'],
                array_map(fn (array $row): array => [
                    $row['order_number'],
                    $row['hours'],
                    self::LABELS[$row['decision']] ?? $row['decision'],
                ], $rows),
            );
            $this->info('Simulação: nada foi cancelado.');

            return self::SUCCESS;
        }

        if (! config('pedidos.auto_cancel_enabled')) {
            $this->warn('Cancelamento automático desligado (MIMOO_AUTO_CANCEL_ENABLED=false). Use --dry-run para ver a lista.');

            return self::FAILURE;
        }

        $result = $canceller->run();
        $this->info("Conferidos: {$result['checked']}. Cancelados: {$result['cancelled']}. Pulados (conferir depois): {$result['skipped']}.");

        return self::SUCCESS;
    }
}
