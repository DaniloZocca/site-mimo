<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-103 (Mimoo PDV, passo 2.1): aparelhos, feiras e locais de estoque. Só cria tabelas `pos_*` novas.
 *
 * `pos_devices` espelha a tabela `devices` do celular (letra, papel, última venda) e ganha campos só do
 * servidor: `revoked_at` (aparelho bloqueado no sync), `last_seen_at`, `app_version` e `schema_version`
 * (cabeçalhos do último sync). O token de acesso do aparelho fica para o passo 2.2.
 *
 * A regra "uma feira aberta por vez" do celular (índice parcial da migration v3 do app) NÃO vem para cá:
 * com vários aparelhos ela vira regra de cada aparelho.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('device_id')->index();
            $table->string('name', 100);
            $table->char('letter', 1)->index();
            $table->string('role', 20);
            $table->unsignedInteger('last_sale_seq')->default(0);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();
            // Só do servidor
            $table->dateTime('revoked_at', 3)->nullable();
            $table->dateTime('last_seen_at', 3)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->unsignedSmallInteger('schema_version')->nullable();
            $table->dateTime('server_updated_at', 3)->nullable();

            $table->index(['server_updated_at', 'id']);
        });

        Schema::create('pos_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('venue', 150)->nullable();
            $table->string('city', 100)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->integer('booth_cost_cents')->default(0);
            $table->integer('travel_cost_cents')->default(0);
            $table->string('status', 20)->default('planned')->index();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();
            $table->dateTime('server_updated_at', 3)->nullable();

            $table->index(['server_updated_at', 'id']);
        });

        Schema::create('pos_stock_locations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->string('type', 20);
            $table->string('name', 150);
            $table->foreignUlid('event_id')->nullable()->constrained('pos_events')->restrictOnDelete();
            $table->foreignUlid('holder_device_id')->nullable()->constrained('pos_devices')->restrictOnDelete();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();
            $table->dateTime('server_updated_at', 3)->nullable();

            $table->index(['server_updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_stock_locations');
        Schema::dropIfExists('pos_events');
        Schema::dropIfExists('pos_devices');
    }
};
