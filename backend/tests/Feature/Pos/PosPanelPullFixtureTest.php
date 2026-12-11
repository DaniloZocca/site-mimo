<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosVariant;
use App\Services\Pos\PosPanel;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Ulid;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-106 (ajuste 3 do Zocca): o pull de um catálogo criado só no painel, como o celular recebe. A resposta
 * fica em `tests/Fixtures/pos/pull-painel.json`, e a mesma cópia está no app
 * (`src/app/testing/pull-painel.json`), onde um teste aplica o pull num banco com as migrations reais e
 * confere que não há erro de FK (`device_id → devices`). Mudou o pull: rode este teste com `POS_UPDATE_FIXTURE=1` e copie o arquivo para o app.
 */
#[Group('characterization')]
class PosPanelPullFixtureTest extends CharacterizationTestCase
{
    use PosSyncClient;

    private const FIXTURE = __DIR__.'/../../Fixtures/pos/pull-painel.json';

    public function test_pull_do_catalogo_do_painel_bate_com_o_arquivo_compartilhado_com_o_app(): void
    {
        $seq = 0;
        Str::createUlidsUsing(function () use (&$seq): Ulid {
            $seq++;

            return Ulid::fromString('01JEPA1NE1PRDTEST'.str_pad((string) $seq, 9, '0', STR_PAD_LEFT));
        });

        $this->pair();
        $panel = app(PosPanel::class);
        $material = $panel->create('materials', ['name' => 'PLA Matte']);
        $filament = $panel->create('filaments', ['material_id' => $material->getKey(), 'brand' => 'VOOLT', 'color' => 'Lilás', 'price_per_kg_cents' => 11990]);
        $box = $panel->create('components', ['name' => 'Saquinho', 'kind' => 'packaging', 'unit_cost_micro' => 397_700]);
        $ring = $panel->create('components', ['name' => 'Argola', 'kind' => 'part', 'unit_cost_micro' => 150_000]);
        $product = $panel->create('products', ['code' => 'GT001', 'name' => 'Gatinho Lilás', 'short_name' => 'Gatinho', 'category' => 'Chaveiros', 'tags' => ['gato']]);
        /** @var PosVariant $variant */
        $variant = $panel->create('variants', [
            'product_id' => $product->getKey(), 'sku' => 'GT001-LILAS', 'color_label' => 'Lilás', 'swatch' => ['#C4B5FD'],
            'filament_id' => $filament->getKey(), 'weight_mg' => 6870, 'print_seconds' => 4896, 'assembly_minutes' => 2,
            'packaging_id' => $box->getKey(),
        ]);
        $panel->create('variant_components', ['variant_id' => $variant->getKey(), 'component_id' => $ring->getKey(), 'qty' => 1]);
        $panel->newPrice($variant, 1990);
        $panel->newCostSettings(['kwh_price_micro' => 900_000, 'printer_kwh_per_hour_milli' => 120, 'labor_per_hour_cents' => 2000, 'default_margin_bp' => 15000]);
        Str::createUlidsNormally();

        $this->travel(3)->seconds();
        $pull = $this->pull()->assertOk()->json();

        if (getenv('POS_UPDATE_FIXTURE') === '1') {
            file_put_contents(self::FIXTURE, json_encode($pull, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $expected = json_decode((string) file_get_contents(self::FIXTURE), true);
        $this->assertSame($expected, $pull, 'pull mudou: atualize tests/Fixtures/pos/pull-painel.json e a cópia do app');
    }
}
