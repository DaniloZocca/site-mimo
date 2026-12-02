<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Color;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;

/**
 * M-101: a ficha técnica 3D e os cuidados da peça vêm do produto (painel), não de texto fixo para todos.
 */
class ProductSpecSheetTest extends CharacterizationTestCase
{
    private const MIGRATION = 'migrations/2026_12_02_000001_add_spec_sheet_and_care_to_products_table.php';

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function productJson(array $attributes): array
    {
        $product = Product::factory()->create($attributes);
        $product->colors()->attach(Color::factory()->create());

        return $this->getJson('/api/products')->assertOk()->json('0');
    }

    public function test_api_devolve_a_ficha_e_os_cuidados_do_proprio_produto(): void
    {
        $data = $this->productJson([
            'spec_technology' => 'FDM',
            'spec_layer_height' => '0.20mm (Padrão)',
            'spec_infill' => '15% Grid',
            'spec_extra' => [
                ['label' => 'Acabamento', 'value' => 'Lixado à mão'],
                ['label' => 'Suportes', 'value' => 'Removidos'],
            ],
            'care_instructions' => "Primeira frase.\r\n\r\n  Segunda frase.  \n",
        ]);

        $this->assertSame('FDM', $data['specs']['technology']);
        $this->assertSame('0.20mm (Padrão)', $data['specs']['layerHeight']);
        $this->assertSame('15% Grid', $data['specs']['infill']);
        $this->assertSame([
            ['label' => 'Acabamento', 'value' => 'Lixado à mão'],
            ['label' => 'Suportes', 'value' => 'Removidos'],
        ], $data['specs']['extra']);
        $this->assertSame(['Primeira frase.', 'Segunda frase.'], $data['careInstructions']);
    }

    public function test_campo_vazio_vira_null_e_cuidados_vazios_viram_lista_vazia(): void
    {
        $data = $this->productJson([
            'spec_technology' => 'FDM',
            'spec_layer_height' => '   ',
            'spec_infill' => null,
            'spec_extra' => null,
            'care_instructions' => null,
        ]);

        $this->assertSame('FDM', $data['specs']['technology']);
        $this->assertNull($data['specs']['layerHeight']);
        $this->assertNull($data['specs']['infill']);
        $this->assertSame([], $data['specs']['extra']);
        $this->assertSame([], $data['careInstructions']);
    }

    public function test_html_sai_como_texto_puro(): void
    {
        $data = $this->productJson(['spec_technology' => '<script>alert(1)</script>']);

        $this->assertSame('<script>alert(1)</script>', $data['specs']['technology']);
        $this->assertStringContainsString(
            '<script>',
            $this->getJson('/api/products')->getContent(),
            'O JSON escapa < e > (a loja mostra como texto, nunca como HTML).'
        );
    }

    public function test_migration_preenche_os_produtos_existentes_com_os_textos_de_antes(): void
    {
        $migration = require database_path(self::MIGRATION);
        $product = Product::factory()->create();

        $migration->down();
        $migration->up();

        $row = DB::table('products')->where('id', $product->getKey())->first();
        $this->assertSame('FDM (Modelagem por Fusão e Deposição)', $row->spec_technology);
        $this->assertSame('0.12mm (Ultra Definição)', $row->spec_layer_height);
        $this->assertSame('20% Padrão Gyroid Resistente', $row->spec_infill);
        $this->assertNull($row->spec_extra);

        // A loja recebe exatamente o que recebia antes da M-101 (texto fixo de antes, copiado aqui)
        $product->colors()->attach(Color::factory()->create());
        $data = $this->getJson('/api/products')->assertOk()->json('0');
        $this->assertSame('FDM (Modelagem por Fusão e Deposição)', $data['specs']['technology']);
        $this->assertSame('0.12mm (Ultra Definição)', $data['specs']['layerHeight']);
        $this->assertSame('20% Padrão Gyroid Resistente', $data['specs']['infill']);
        $this->assertSame([
            'Peça impressa em 3D: resistente e durável.',
            'Evite expor a temperaturas acima de 55°C (como água fervente ou painel do carro ao sol).',
            'Para limpeza, utilize pano levemente umedecido ou água corrente fria com sabão neutro.',
        ], $data['careInstructions']);
    }

    public function test_padrao_do_formulario_e_igual_ao_da_migration(): void
    {
        $migration = require database_path(self::MIGRATION);
        $product = Product::factory()->create();
        $migration->down();
        $migration->up();

        $row = DB::table('products')->where('id', $product->getKey())->first();
        $this->assertSame(Product::DEFAULT_SPEC_TECHNOLOGY, $row->spec_technology);
        $this->assertSame(Product::DEFAULT_SPEC_LAYER_HEIGHT, $row->spec_layer_height);
        $this->assertSame(Product::DEFAULT_SPEC_INFILL, $row->spec_infill);
        $this->assertSame(Product::DEFAULT_CARE_INSTRUCTIONS, $row->care_instructions);
    }
}
