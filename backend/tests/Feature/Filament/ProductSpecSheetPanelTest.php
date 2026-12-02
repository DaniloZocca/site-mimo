<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\Size;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;

/**
 * M-101: ficha técnica 3D e "Cuidados com a Peça" editáveis por produto na aba "Parâmetros Fabris".
 */
class ProductSpecSheetPanelTest extends CharacterizationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function product(): Product
    {
        $product = Product::factory()->create([
            'spec_technology' => Product::DEFAULT_SPEC_TECHNOLOGY,
            'spec_layer_height' => Product::DEFAULT_SPEC_LAYER_HEIGHT,
            'spec_infill' => Product::DEFAULT_SPEC_INFILL,
            'care_instructions' => Product::DEFAULT_CARE_INSTRUCTIONS,
        ]);
        $product->categories()->attach(Category::factory()->create());
        $product->sizes()->attach(Size::factory()->create());
        $product->colors()->attach(Color::factory()->create());

        return $product;
    }

    public function test_produto_novo_vem_com_os_textos_padrao_e_sem_itens_livres(): void
    {
        Livewire::test(CreateProduct::class)
            ->assertFormSet([
                'spec_technology' => Product::DEFAULT_SPEC_TECHNOLOGY,
                'spec_layer_height' => Product::DEFAULT_SPEC_LAYER_HEIGHT,
                'spec_infill' => Product::DEFAULT_SPEC_INFILL,
                'care_instructions' => Product::DEFAULT_CARE_INSTRUCTIONS,
                'spec_extra' => [],
            ])
            ->assertSee('Ficha Técnica 3D (aparece na loja)');
    }

    public function test_editar_grava_a_ficha_os_itens_livres_na_ordem_e_os_cuidados(): void
    {
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm([
                'spec_technology' => 'FDM',
                'spec_layer_height' => '',
                'spec_infill' => '15% Grid',
                'spec_extra' => [
                    ['label' => 'Suportes', 'value' => 'Removidos'],
                    ['label' => 'Acabamento', 'value' => 'Lixado à mão'],
                ],
                'care_instructions' => "Não deixe no sol.\nLimpe com pano seco.",
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('FDM', $product->spec_technology);
        $this->assertNull($product->spec_layer_height);
        $this->assertSame('15% Grid', $product->spec_infill);
        $this->assertSame([
            ['label' => 'Suportes', 'value' => 'Removidos'],
            ['label' => 'Acabamento', 'value' => 'Lixado à mão'],
        ], $product->specExtraItems());
        $this->assertSame(['Não deixe no sol.', 'Limpe com pano seco.'], $product->careInstructionLines());
    }

    public function test_texto_acima_do_limite_da_erro_no_campo_e_nao_grava(): void
    {
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm([
                'spec_technology' => str_repeat('a', 81),
                'spec_layer_height' => str_repeat('a', 61),
                'spec_infill' => str_repeat('a', 61),
                'care_instructions' => str_repeat('a', 1001),
            ])
            ->call('save')
            ->assertHasFormErrors(['spec_technology', 'spec_layer_height', 'spec_infill', 'care_instructions']);

        $this->assertSame(Product::DEFAULT_SPEC_TECHNOLOGY, $product->fresh()->spec_technology);
    }

    public function test_item_livre_tem_limite_de_nome_valor_e_quantidade(): void
    {
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm(['spec_extra' => [
                ['label' => str_repeat('n', 31), 'value' => str_repeat('v', 61)],
                ['label' => 'Sem valor', 'value' => ''],
            ]])
            ->call('save')
            ->assertHasFormErrors();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm(['spec_extra' => array_fill(0, 7, ['label' => 'Item', 'value' => 'Valor'])])
            ->call('save')
            ->assertHasFormErrors(['spec_extra']);

        $this->assertSame([], $product->fresh()->specExtraItems());
    }

    public function test_alegacao_ambiental_e_recusada_em_todos_os_campos_novos(): void
    {
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm([
                'spec_technology' => 'Impressão ecológica',
                'spec_layer_height' => 'Camada sustentável',
                'spec_infill' => '100% biodegradável',
                'spec_extra' => [['label' => 'Atóxico', 'value' => 'Sim']],
                'care_instructions' => "Material de energia limpa.\nLimpe com pano.",
            ])
            ->call('save')
            ->assertHasFormErrors(['spec_technology', 'spec_layer_height', 'spec_infill', 'care_instructions'])
            ->assertSee('não pode ter alegação ambiental ou de saúde sem comprovação');

        $product->refresh();
        $this->assertSame(Product::DEFAULT_SPEC_TECHNOLOGY, $product->spec_technology);
        $this->assertSame([], $product->specExtraItems());
    }

    public function test_nome_do_item_livre_com_alegacao_e_recusado(): void
    {
        $product = $this->product();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm(['spec_extra' => [['label' => 'Ecológico', 'value' => 'Sim']]])
            ->call('save')
            ->assertSee('não pode ter alegação ambiental ou de saúde sem comprovação');

        $this->assertSame([], $product->fresh()->specExtraItems());
    }
}
