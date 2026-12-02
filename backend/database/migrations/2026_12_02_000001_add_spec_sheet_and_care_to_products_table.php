<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-101: ficha técnica 3D e "Cuidados com a Peça" editáveis por produto no painel.
 * Antes os textos eram fixos no `ProductResource`, iguais para todos. Os produtos que já existem recebem
 * esses mesmos textos (a loja fica igual no dia do deploy). Os valores ficam escritos aqui (sem ler
 * `Product::DEFAULT_*`) para a migration não mudar se o padrão do formulário mudar.
 */
return new class extends Migration
{
    private const TECHNOLOGY = 'FDM (Modelagem por Fusão e Deposição)';

    private const LAYER_HEIGHT = '0.12mm (Ultra Definição)';

    private const INFILL = '20% Padrão Gyroid Resistente';

    private const CARE = "Peça impressa em 3D: resistente e durável.\n"
        ."Evite expor a temperaturas acima de 55°C (como água fervente ou painel do carro ao sol).\n"
        .'Para limpeza, utilize pano levemente umedecido ou água corrente fria com sabão neutro.';

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('spec_technology', 80)->nullable();
            $table->string('spec_layer_height', 60)->nullable();
            $table->string('spec_infill', 60)->nullable();
            // Itens livres da ficha: lista de {label, value}, no máximo 6 (validado no painel)
            $table->json('spec_extra')->nullable();
            // Uma frase por linha; vazio = a aba some da loja
            $table->text('care_instructions')->nullable();
        });

        DB::table('products')->update([
            'spec_technology' => self::TECHNOLOGY,
            'spec_layer_height' => self::LAYER_HEIGHT,
            'spec_infill' => self::INFILL,
            'care_instructions' => self::CARE,
        ]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['spec_technology', 'spec_layer_height', 'spec_infill', 'spec_extra', 'care_instructions']);
        });
    }
};
