<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-106 (Mimoo PDV, passo 2.4): "Marcar como resolvida" no painel. `pos_divergences` é só de inserção, então a
 * resolução é outra linha (uma por divergência, igual ao estorno da venda), com a nota e quem resolveu. Só cria
 * uma tabela `pos_*` nova; nenhuma tabela da loja muda. Não vai para o celular (o sync não conhece a tabela).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_divergence_resolutions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('divergence_id')->unique()->constrained('pos_divergences')->restrictOnDelete();
            $table->string('note', 500);
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_divergence_resolutions');
    }
};
