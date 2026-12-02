<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M-97: cancela sozinho o pedido "Aguardando pagamento" criado há mais de 1 dia, depois de perguntar ao
 * Mercado Pago o status de cada pagamento do pedido (fora de qualquer transação, regra 4).
 *
 * Regras (decisão do Zocca em 2026-12-02):
 * - pedido em "Pagamento em revisão": nunca (fica para o Zocca);
 * - pagamento `approved`: não cancela, loga o aviso;
 * - `pending` / `in_process` / `authorized`: só cancela com `date_of_expiration` já vencida; sem vencimento
 *   (ex.: cartão em análise) nunca cancela sozinho;
 * - pagamento não encontrado (404) ou erro na consulta: não cancela, loga;
 * - pedido sem nenhum external_id gravado (falha ou timeout do gateway no checkout): busca no Mercado Pago pelo
 *   número do pedido (num timeout a cobrança pode existir sem ter sido gravada); sem nada lá = "sem pagamento";
 *   busca com erro = não cancela;
 * - o vencimento só conta com uma folga de EXPIRATION_GRACE_MINUTES (PIX pago no último minuto, relógio);
 * - qualquer outro status (cancelado, recusado, vencido, estornado): pode cancelar.
 * Pedido que não pôde ser decidido ganha um "não conferir até" no cache, para não prender a rodada.
 */
class UnpaidOrderAutoCanceller
{
    public const MAX_AGE_HOURS = 24;

    public const BATCH_SIZE = 20;

    /** Não conferir de novo na rodada seguinte (de hora em hora): a margem garante que os outros pedidos passem. */
    public const RECHECK_AFTER_MINUTES = 65;

    /** Folga depois do date_of_expiration antes de considerar o pagamento vencido. */
    public const EXPIRATION_GRACE_MINUTES = 30;

    public const CANCELLATION_NOTE = 'Pedido cancelado automaticamente: pagamento não confirmado em 1 dia.';

    public const DECISION_CANCEL = 'cancelar';

    public const DECISION_APPROVED = 'aprovado_sem_confirmacao';

    public const DECISION_PENDING_NOT_EXPIRED = 'pendente_no_prazo';

    public const DECISION_PENDING_NO_EXPIRATION = 'pendente_sem_vencimento';

    public const DECISION_LOOKUP_FAILED = 'consulta_falhou';

    private const PENDING_STATUSES = ['pending', 'in_process', 'authorized'];

    public function __construct(
        private readonly MercadoPagoService $mercadoPago,
        private readonly ProductionWorkflowService $workflow,
    ) {}

    /**
     * Pedidos que passaram de 1 dia sem pagamento, mais antigos primeiro (sem os em revisão).
     *
     * @return Builder<Order>
     */
    public function candidates(): Builder
    {
        return Order::query()
            ->where('status', OrderStatus::PENDING_PAYMENT->value)
            ->where('created_at', '<=', now()->subHours(self::MAX_AGE_HOURS))
            ->whereDoesntHave('productionLogs', fn (Builder $logs): Builder => $logs->paymentReview())
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Uma rodada: até BATCH_SIZE pedidos que não estão em "não conferir até".
     *
     * @return array{checked: int, cancelled: int, skipped: int}
     */
    public function run(): array
    {
        $checked = 0;
        $cancelled = 0;
        $skipped = 0;

        // Só os ids (cancelar encolhe o conjunto, o que desloca uma paginação por OFFSET)
        foreach ($this->candidates()->pluck('id') as $orderId) {
            if ($checked >= self::BATCH_SIZE) {
                break;
            }

            if (Cache::has(self::skipKey($orderId))) {
                $skipped++;

                continue;
            }

            $order = Order::find($orderId);
            if ($order === null) {
                continue;
            }

            $checked++;
            [$decision, $recheckAt] = $this->decide($order);

            if ($decision === self::DECISION_CANCEL) {
                $cancelled += $this->cancel($order) ? 1 : 0;

                continue;
            }

            $this->postpone($order, $decision, $recheckAt);
        }

        return ['checked' => $checked, 'cancelled' => $cancelled, 'skipped' => $skipped];
    }

    /**
     * Só consulta (para o --dry-run): não grava nada, não usa nem marca o "não conferir até".
     *
     * @return list<array{order_number: string, hours: int, decision: string}>
     */
    public function preview(int $limit = 200): array
    {
        $rows = [];

        foreach ($this->candidates()->limit($limit)->get() as $order) {
            [$decision] = $this->decide($order);
            $rows[] = [
                'order_number' => $order->order_number,
                'hours' => (int) $order->created_at->diffInHours(now()),
                'decision' => $decision,
            ];
        }

        return $rows;
    }

    /**
     * @return array{0: string, 1: ?CarbonImmutable} decisão e, se não for cancelar, quando conferir de novo
     */
    public function decide(Order $order): array
    {
        $paymentIds = $order->payments()
            ->whereNotNull('external_id')
            ->where('external_id', '!=', '')
            ->pluck('external_id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        if ($paymentIds === []) {
            $found = $this->mercadoPago->searchPaymentIdsByExternalReference($order->order_number);

            if ($found === null) {
                return [self::DECISION_LOOKUP_FAILED, null];
            }

            $paymentIds = $found;
        }

        $recheckAt = null;

        foreach ($paymentIds as $paymentId) {
            $payment = $this->mercadoPago->getPayment((string) $paymentId);

            if ($payment === null) {
                // 404 (pagamento não encontrado nesta conta) ou erro: o getPayment já registrou o erro
                return [self::DECISION_LOOKUP_FAILED, null];
            }

            $status = (string) ($payment['status'] ?? '');

            if ($status === 'approved') {
                return [self::DECISION_APPROVED, null];
            }

            if (! in_array($status, self::PENDING_STATUSES, true)) {
                continue; // recusado, cancelado, vencido, estornado: este pagamento não segura o pedido
            }

            $expiration = self::parseDate($payment['date_of_expiration'] ?? null);

            if ($expiration === null) {
                return [self::DECISION_PENDING_NO_EXPIRATION, null];
            }

            $expiredAt = $expiration->addMinutes(self::EXPIRATION_GRACE_MINUTES);

            if ($expiredAt->isFuture()) {
                $recheckAt = $recheckAt === null ? $expiredAt : max($recheckAt, $expiredAt);
            }
        }

        if ($recheckAt !== null) {
            return [self::DECISION_PENDING_NOT_EXPIRED, $recheckAt];
        }

        return [self::DECISION_CANCEL, null];
    }

    private function cancel(Order $order): bool
    {
        // Mesmo cuidado do painel: só grava se ainda estiver pendente e não tiver entrado em revisão no meio
        // do caminho (o webhook pode ter registrado um pagamento entre a consulta e o UPDATE)
        $cancelled = $this->workflow->transitionFrom(
            $order,
            OrderStatus::PENDING_PAYMENT,
            OrderStatus::CANCELLED,
            self::CANCELLATION_NOTE,
            guard: fn (Builder $query): Builder => $query->whereDoesntHave(
                'productionLogs',
                fn (Builder $logs): Builder => $logs->paymentReview(),
            ),
        );

        if ($cancelled) {
            Log::info('Pedido cancelado automaticamente: pagamento não confirmado em 1 dia.', [
                'order_number' => $order->order_number,
            ]);
        }

        return $cancelled;
    }

    private function postpone(Order $order, string $decision, ?CarbonImmutable $recheckAt): void
    {
        $until = $recheckAt ?? CarbonImmutable::now()->addMinutes(self::RECHECK_AFTER_MINUTES);
        Cache::put(self::skipKey($order->getKey()), true, $until);

        // Aviso no máximo 1 vez por dia por pedido e motivo (o pedido volta a ser conferido toda hora)
        if ($decision === self::DECISION_PENDING_NOT_EXPIRED
            || ! Cache::add("mimoo:auto-cancel:aviso:{$order->getKey()}:{$decision}", true, now()->addDay())) {
            return;
        }

        $message = match ($decision) {
            self::DECISION_APPROVED => 'Cancelamento automático não feito: o Mercado Pago diz que o pagamento foi aprovado, mas o pedido segue pendente. Verificar.',
            self::DECISION_PENDING_NO_EXPIRATION => 'Cancelamento automático não feito: pagamento em andamento sem data de vencimento (ex.: cartão em análise). Verificar.',
            default => 'Cancelamento automático não feito: não foi possível consultar o pagamento no Mercado Pago (não encontrado ou erro).',
        };

        Log::warning($message, ['order_number' => $order->order_number, 'decision' => $decision]);
    }

    private static function skipKey(string $orderId): string
    {
        return "mimoo:auto-cancel:nao-conferir-ate:{$orderId}";
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
