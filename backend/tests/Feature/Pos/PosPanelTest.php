<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Exceptions\AppendOnlyViolationException;
use App\Exceptions\PosPanelValidationException;
use App\Filament\Resources\Pos\PosComponentResource\Pages\CreatePosComponent;
use App\Filament\Resources\Pos\PosCostSettingResource\Pages\CreatePosCostSetting;
use App\Filament\Resources\Pos\PosDeviceResource\Pages\ListPosDevices;
use App\Filament\Resources\Pos\PosFilamentResource\Pages\EditPosFilament;
use App\Filament\Resources\Pos\PosProductResource\Pages\CreatePosProduct;
use App\Filament\Resources\Pos\PosVariantResource\Pages\CreatePosVariant;
use App\Filament\Resources\Pos\PosVariantResource\Pages\EditPosVariant;
use App\Filament\Resources\Pos\PosVariantResource\RelationManagers\PricesRelationManager;
use App\Models\Pos\PosComponent;
use App\Models\Pos\PosCostSetting;
use App\Models\Pos\PosDevice;
use App\Models\Pos\PosDivergence;
use App\Models\Pos\PosDivergenceResolution;
use App\Models\Pos\PosFilament;
use App\Models\Pos\PosPairingCode;
use App\Models\Pos\PosPrice;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosVariant;
use App\Models\User;
use App\Services\Pos\PosDeviceTokens;
use App\Services\Pos\PosPanel;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-106 (Mimoo PDV, passo 2.4): o painel Filament escreve no catálogo do PDV pelas mesmas regras do sync.
 * Ajustes do Zocca cobertos aqui: 1 (custo em micro), 3 (aparelho "Painel" antes de qualquer cadastro, sem
 * parear nem bloquear) e 4 (convite só admin, código uma vez, fora de log e de notificação).
 */
#[Group('characterization')]
class PosPanelTest extends CharacterizationTestCase
{
    use PosSyncClient;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    // ---- Ajuste 3: aparelho do painel ------------------------------------------------------------------

    public function test_produto_criado_no_painel_chega_ao_celular_com_o_aparelho_painel_antes(): void
    {
        $this->pair();

        Livewire::test(CreatePosProduct::class)
            ->fillForm(['code' => 'CH002', 'name' => 'Chaveiro Gatinho', 'short_name' => 'Gatinho', 'category' => 'Chaveiros'])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = PosProduct::query()->where('code', 'CH002')->firstOrFail();
        $this->assertSame(PosPanel::PANEL_DEVICE_ID, $product->device_id);
        $this->assertNull($product->getAttribute('server_updated_by'));
        $this->assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/', (string) $product->getKey());

        $panel = PosDevice::query()->findOrFail(PosPanel::PANEL_DEVICE_ID);
        $this->assertSame('Z', $panel->letter);
        $this->assertNull($panel->getAttribute('token_hash'));
        $this->assertTrue($panel->server_updated_at->lessThan($product->server_updated_at));

        // Página a página (limit 1), a linha do painel vem antes do produto
        $this->travel(3)->seconds();
        $order = [];
        $checkpoint = null;
        do {
            $page = $this->pull($checkpoint, 1)->assertOk();
            foreach ($page->json('changes') as $table => $change) {
                foreach ($change['upserted'] as $row) {
                    $order[] = $table.':'.$row['id'];
                }
            }
            $checkpoint = $page->json('checkpoint');
        } while ($page->json('has_more'));

        $this->assertLessThan(
            array_search('products:'.$product->getKey(), $order, true),
            array_search('devices:'.PosPanel::PANEL_DEVICE_ID, $order, true),
        );
    }

    public function test_painel_nao_pareia_nem_libera_a_letra_z(): void
    {
        $code = app(PosDeviceTokens::class)->createPairingCode()['code'];

        $this->pairRequest($code, PosPanel::PANEL_DEVICE_ID, 'Y')->assertStatus(422);
        $this->pairRequest($code, self::PHONE_A, 'Z')->assertStatus(409)->assertJsonPath('code', 'letter_in_use');
        $this->pairRequest($code, self::PHONE_A, 'A')->assertCreated();
    }

    public function test_painel_nao_aparece_nem_e_bloqueavel(): void
    {
        $this->pair();
        $panelDevice = app(PosPanel::class)->panelDevice();

        Livewire::test(ListPosDevices::class)
            ->assertCanSeeTableRecords([PosDevice::query()->findOrFail(self::PHONE_A)])
            ->assertCanNotSeeTableRecords([$panelDevice]);

        $this->assertFalse(app(PosPanel::class)->revoke($panelDevice));
        $this->artisan('mimoo:pdv-revogar', ['aparelho' => 'Z'])->assertFailed();
        $this->assertNull($panelDevice->fresh()?->revoked_at);
    }

    public function test_bloquear_pelo_painel_derruba_o_token(): void
    {
        $this->pair();

        Livewire::test(ListPosDevices::class)
            ->callTableAction('revoke', PosDevice::query()->findOrFail(self::PHONE_A));

        $this->pull()->assertStatus(401)->assertJsonPath('code', 'device_revoked');
    }

    // ---- Edição do painel x celular ----------------------------------------------------------------------

    public function test_edicao_no_painel_vai_no_pull_e_faz_o_update_antigo_do_celular_dar_conflict(): void
    {
        $this->pair();
        $this->push($this->catalogOps())->assertOk();
        $this->travel(3)->seconds();
        $base = $this->pull()->json('changes.filaments.upserted.0.server_updated_at');

        $offline = $this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 13000, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update', $base);
        $this->travel(5)->minutes();

        Livewire::test(EditPosFilament::class, ['record' => self::ulid('FM', 1)])
            ->fillForm(['price_per_kg_cents' => '150,00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $filament = PosFilament::query()->findOrFail(self::ulid('FM', 1));
        $this->assertSame(15000, $filament->price_per_kg_cents);
        $this->assertSame(self::PHONE_A, $filament->device_id, 'quem criou continua o mesmo');
        $this->assertNull($filament->getAttribute('server_updated_by'));

        $this->push([$offline])->assertOk()->assertJsonPath('rejected.0.reason', 'conflict');

        $this->travel(3)->seconds();
        $this->pull()->assertJsonPath('changes.filaments.upserted.0.price_per_kg_cents', 15000);
    }

    public function test_painel_recusa_o_que_o_push_recusaria(): void
    {
        $this->expectException(PosPanelValidationException::class);

        app(PosPanel::class)->create('variants', ['product_id' => self::ulid('PR', 404), 'sku' => 'X']);
    }

    public function test_variacao_com_peso_em_gramas_e_horas_vira_mg_e_segundos(): void
    {
        $product = app(PosPanel::class)->create('products', ['code' => 'FL001', 'name' => 'Flor Passador de Linha', 'short_name' => 'Flor', 'category' => 'Flores']);

        Livewire::test(CreatePosVariant::class)
            ->fillForm([
                'product_id' => $product->getKey(), 'sku' => 'FL001-ROSA', 'color_label' => 'Rosa', 'swatch' => ['#FF85B2'],
                'weight_mg' => '6,87', 'print_seconds' => '1,36', 'assembly_minutes' => 2,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $variant = PosVariant::query()->where('sku', 'FL001-ROSA')->firstOrFail();
        $this->assertSame(6870, $variant->weight_mg);
        $this->assertSame(4896, $variant->print_seconds);

        Livewire::test(CreatePosVariant::class)
            ->fillForm(['product_id' => $product->getKey(), 'sku' => 'FL001-AZUL', 'weight_mg' => '6,8701', 'print_seconds' => '1', 'assembly_minutes' => 0])
            ->call('create')
            ->assertHasFormErrors(['weight_mg']);
    }

    // ---- Ajuste 1: custo em micro --------------------------------------------------------------------------

    public function test_componente_guarda_o_custo_em_micro_sem_passar_pelo_centavo(): void
    {
        Livewire::test(CreatePosComponent::class)
            ->fillForm(['name' => 'Argola', 'kind' => 'part', 'unit_cost_micro' => '0,3977'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(397_700, PosComponent::query()->where('name', 'Argola')->firstOrFail()->unit_cost_micro);

        Livewire::test(CreatePosComponent::class)
            ->fillForm(['name' => 'Ímã', 'kind' => 'part', 'unit_cost_micro' => '0,0000001'])
            ->call('create')
            ->assertHasFormErrors(['unit_cost_micro']);
    }

    public function test_parametros_de_custo_viram_linha_nova(): void
    {
        $first = app(PosPanel::class)->newCostSettings([
            'kwh_price_micro' => 900_000, 'printer_kwh_per_hour_milli' => 120,
            'labor_per_hour_cents' => 2000, 'default_margin_bp' => 15000,
        ]);
        $this->travel(1)->minutes();

        Livewire::test(CreatePosCostSetting::class)
            ->assertFormSet(['kwh_price_micro' => '0,9', 'default_margin_bp' => '150'])
            ->fillForm(['kwh_price_micro' => '1,2345', 'printer_kwh_per_hour_milli' => '0,15', 'default_margin_bp' => '37,5'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(900_000, $first->fresh()?->kwh_price_micro, 'a linha antiga não muda');
        $latest = PosCostSetting::query()->orderByDesc('valid_from')->firstOrFail();
        $this->assertSame(1_234_500, $latest->kwh_price_micro);
        $this->assertSame(150, $latest->printer_kwh_per_hour_milli);
        $this->assertSame(3750, $latest->default_margin_bp);
        $this->assertSame(2000, $latest->labor_per_hour_cents);
    }

    // ---- Preço de venda --------------------------------------------------------------------------------------

    public function test_novo_preco_e_linha_nova_e_a_antiga_fica(): void
    {
        $panel = app(PosPanel::class);
        $product = $panel->create('products', ['code' => 'CH003', 'name' => 'Chaveiro Sapo', 'short_name' => 'Sapo', 'category' => 'Chaveiros']);
        /** @var PosVariant $variant */
        $variant = $panel->create('variants', ['product_id' => $product->getKey(), 'sku' => 'CH003-VERDE']);
        $old = $panel->newPrice($variant, 1500);
        $this->travel(1)->minutes();

        Livewire::test(PricesRelationManager::class, ['ownerRecord' => $variant, 'pageClass' => EditPosVariant::class])
            ->callTableAction('newPrice', data: ['sale_price_cents' => '12,90'])
            ->assertHasNoTableActionErrors();

        $prices = PosPrice::query()->where('variant_id', $variant->getKey())->orderBy('valid_from')->pluck('sale_price_cents')->all();
        $this->assertSame([1500, 1290], $prices);
        $this->assertSame(1500, $old->fresh()?->sale_price_cents);

        Livewire::test(PricesRelationManager::class, ['ownerRecord' => $variant, 'pageClass' => EditPosVariant::class])
            ->callTableAction('newPrice', data: ['sale_price_cents' => '0'])
            ->assertHasTableActionErrors(['sale_price_cents']);
    }

    // ---- Ajuste 4: convite ------------------------------------------------------------------------------------

    public function test_convite_aparece_uma_vez_e_nao_vai_para_log_nem_notificacao(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });

        $component = Livewire::test(ListPosDevices::class)
            ->callAction('invite')
            ->assertActionMounted('showInvite');

        $text = (string) $component->instance()->mountedActionsArguments[0]['text'];
        $code = (string) json_decode($text, true)['code'];
        $this->assertSame(22, strlen($code));
        $this->assertTrue(PosPairingCode::query()->where('code_hash', PosDeviceTokens::hash($code))->exists());
        $component->assertSee($code, false);

        $this->assertStringNotContainsString($code, implode("\n", $logged));
        $this->assertStringNotContainsString($code, (string) json_encode(session()->all()));
        $this->assertStringNotContainsString($code, (string) json_encode(PosPairingCode::query()->get()->toArray()));

        // Fechou: o texto sai do estado da tela
        $component->call('unmountAction');
        $this->assertStringNotContainsString($code, (string) json_encode($component->instance()->mountedActionsArguments));

        // O código funciona no celular
        $this->pairRequest($code)->assertCreated();
    }

    public function test_so_admin_entra_no_painel_do_pdv(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->get('/admin/pos/pos-devices')->assertForbidden();
        $this->get('/admin/pdv/vendas-por-canal')->assertForbidden();
        $this->assertSame(0, PosPairingCode::query()->count());
    }

    // ---- Divergências -----------------------------------------------------------------------------------------

    public function test_resolver_divergencia_grava_resolucao_e_nao_muda_a_divergencia(): void
    {
        $this->pair();
        $this->push([...$this->catalogOps(), ...$this->saleOps()])->assertOk();
        $divergence = PosDivergence::query()->where('kind', PosDivergence::NEGATIVE_STOCK)->firstOrFail();
        $before = $divergence->toArray();

        $this->assertTrue(app(PosPanel::class)->resolveDivergence($divergence, 'Contei: faltou lançar a produção.', $this->admin->id));
        $this->assertFalse(app(PosPanel::class)->resolveDivergence($divergence, 'De novo', $this->admin->id));

        $resolution = PosDivergenceResolution::query()->where('divergence_id', $divergence->getKey())->sole();
        $this->assertSame($this->admin->id, $resolution->resolved_by);
        $this->assertSame($before, $divergence->fresh()?->toArray());

        $this->expectException(AppendOnlyViolationException::class);
        $resolution->update(['note' => 'outra']);
    }

    public function test_nota_vazia_nao_resolve(): void
    {
        $this->pair();
        $this->push([...$this->catalogOps(), ...$this->saleOps()])->assertOk();
        $divergence = PosDivergence::query()->firstOrFail();

        $this->expectException(PosPanelValidationException::class);
        app(PosPanel::class)->resolveDivergence($divergence, '   ', null);
    }
}
