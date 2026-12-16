<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory, HasVersion4Uuids;

    /**
     * Campos protegidos contra Mass Assignment: status, total_cents e paid_at
     * são alterados exclusivamente por métodos de negócio e eventos de checkout/pagamento.
     */
    protected $fillable = [
        'order_number',
        'tracking_token',
        'customer_name',
        'customer_email',
        'customer_cpf',
        'customer_phone',
        'shipping_address',
        'shipping_cost_cents',
        'carrier_tracking_code',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'shipping_address' => 'array',
            'total_cents' => 'integer',
            'shipping_cost_cents' => 'integer',
            'shipping_delivery_days' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function productionLogs(): HasMany
    {
        return $this->hasMany(ProductionLog::class)->orderBy('created_at', 'desc');
    }

    /** Status de pedido pago: o pagamento aprovado libera `pending_payment → in_queue` e daí só anda para frente. */
    public const PAID_STATUSES = [
        OrderStatus::IN_QUEUE,
        OrderStatus::PRINTING,
        OrderStatus::FINISHING_AND_PACKAGING,
        OrderStatus::SHIPPED,
        OrderStatus::DELIVERED,
    ];

    /**
     * M-106: pedidos pagos (critério único para relatórios, só leitura). Ficam fora `pending_payment` (inclusive
     * "Pagamento em revisão", que é pendente ou cancelado) e `cancelled` (onde termina o pedido estornado).
     */
    public function scopePaid(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn (OrderStatus $s): string => $s->value, self::PAID_STATUSES));
    }

    /**
     * Pedidos com pagamento aguardando revisão humana: ainda pendentes ou cancelados e com registro
     * interno de divergência ou de pagamento após cancelamento. Pedido já liberado não entra.
     */
    public function scopeInPaymentReview(Builder $query): Builder
    {
        return $query
            ->whereIn('status', [OrderStatus::PENDING_PAYMENT->value, OrderStatus::CANCELLED->value])
            ->whereHas('productionLogs', fn (Builder $logs) => $logs->paymentReview());
    }

    public function isInPaymentReview(): bool
    {
        if (! in_array($this->status, [OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED], true)) {
            return false;
        }

        // Pré-carregado pela listagem do painel (withExists); fora dela, consulta direto
        return (bool) ($this->payment_review_exists ?? $this->productionLogs()->paymentReview()->exists());
    }
}
