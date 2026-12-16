<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-103 (Mimoo PDV, passo 2.1): vendas, pagamentos, estornos, caixa e o livro-razão de estoque. Só cria
 * tabelas `pos_*` novas.
 *
 * São tabelas de EVENTO, só de inserção (append-only): estorno e ajuste são registros novos, nunca
 * UPDATE/DELETE. O banco não tem gatilho (o site não usa SQL específico de banco); quem trava é o model
 * (`App\Models\Pos\Concerns\AppendOnly`), inclusive no update/delete em massa pelo builder.
 *
 * `created_at` é a hora do celular (UTC, milissegundos); `received_at` é a hora em que o servidor recebeu
 * o registro, usada no checkpoint do pull (nunca o relógio do celular).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sales', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('short_code', 20)->unique();
            $table->foreignUlid('event_id')->nullable()->constrained('pos_events')->restrictOnDelete();
            $table->string('customer_origin', 100)->nullable();
            $table->integer('subtotal_cents');
            $table->integer('discount_cents')->default(0);
            $table->integer('total_cents');
            $table->string('discount_reason', 200)->nullable();
            $this->eventTimestamps($table);

            $table->index(['event_id', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('pos_sale_items', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('sale_id')->constrained('pos_sales')->restrictOnDelete();
            $table->foreignUlid('variant_id')->constrained('pos_variants')->restrictOnDelete();
            $table->foreignUlid('bundle_id')->nullable()->constrained('pos_bundles')->restrictOnDelete();
            $table->integer('qty');
            $table->integer('unit_price_cents_snapshot');
            $table->bigInteger('unit_cost_micro_snapshot');
            $table->integer('discount_cents')->default(0);
            $this->eventTimestamps($table);
        });

        Schema::create('pos_payments', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('sale_id')->constrained('pos_sales')->restrictOnDelete();
            $table->string('method', 20);
            $table->string('card_type', 10)->nullable();
            $table->integer('amount_cents');
            $table->integer('received_cents')->nullable();
            $table->integer('change_cents')->nullable();
            $table->string('bank_account', 100)->nullable();
            $table->string('card_brand', 40)->nullable();
            $table->unsignedSmallInteger('installments')->nullable();
            $table->string('external_ref', 100)->nullable();
            $table->string('status', 30)->index();
            $this->eventTimestamps($table);
        });

        Schema::create('pos_payment_confirmations', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('payment_id')->unique()->constrained('pos_payments')->restrictOnDelete();
            $table->string('note', 200)->nullable();
            $this->eventTimestamps($table);
        });

        Schema::create('pos_sale_voids', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('sale_id')->unique()->constrained('pos_sales')->restrictOnDelete();
            $table->string('reason', 200);
            $this->eventTimestamps($table);
        });

        Schema::create('pos_cash_entries', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('type', 30);
            // Pode ser negativo (retirada)
            $table->integer('amount_cents');
            $table->string('bank_account', 100)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignUlid('event_id')->nullable()->constrained('pos_events')->restrictOnDelete();
            $this->eventTimestamps($table);
        });

        Schema::create('pos_stock_movements', function (Blueprint $table): void {
            $this->identity($table);
            $table->foreignUlid('variant_id')->constrained('pos_variants')->restrictOnDelete();
            $table->foreignUlid('location_id')->constrained('pos_stock_locations')->restrictOnDelete();
            // Com sinal: entrada positiva, saída negativa
            $table->integer('qty');
            $table->string('type', 20);
            $table->string('ref_type', 30)->nullable();
            $table->ulid('ref_id')->nullable();
            $table->string('reason', 200)->nullable();
            $this->eventTimestamps($table);

            $table->index(['variant_id', 'location_id']);
            $table->index(['ref_type', 'ref_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_stock_movements');
        Schema::dropIfExists('pos_cash_entries');
        Schema::dropIfExists('pos_sale_voids');
        Schema::dropIfExists('pos_payment_confirmations');
        Schema::dropIfExists('pos_payments');
        Schema::dropIfExists('pos_sale_items');
        Schema::dropIfExists('pos_sales');
    }

    /**
     * Id ULID vindo do celular e o aparelho que criou o registro.
     */
    private function identity(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('device_id')->constrained('pos_devices')->restrictOnDelete();
    }

    private function eventTimestamps(Blueprint $table): void
    {
        $table->dateTime('created_at', 3);
        $table->dateTime('received_at', 3);

        $table->index(['received_at', 'id']);
    }
};
