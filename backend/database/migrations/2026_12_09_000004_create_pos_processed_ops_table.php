<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-103 (Mimoo PDV, passo 2.1): operações do outbox do celular já aplicadas pelo push. Só cria tabela
 * `pos_*` nova.
 *
 * `op_id` é o id da linha do outbox (ULID do celular) e é a chave primária: um push repetido acha a
 * operação aqui e responde "duplicada" sem gravar de novo (CONTEXTO §11 do app). Só entra operação
 * aceita; a recusada pode ser reenviada. Tabela só de inserção (`AppendOnly` no model).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_processed_ops', function (Blueprint $table): void {
            $table->ulid('op_id')->primary();
            $table->foreignUlid('device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->string('entity', 40);
            $table->ulid('entity_id');
            $table->string('op', 10);
            $table->dateTime('created_at', 3);
            $table->dateTime('received_at', 3);

            $table->index(['device_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_processed_ops');
    }
};
