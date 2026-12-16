<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosProcessedOp;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\BuildsPosRecords;

/**
 * M-103 (Mimoo PDV, passo 2.1): tabelas `pos_*` que espelham o SQLite do celular, mais `pos_devices` e
 * `pos_processed_ops`.
 */
#[Group('characterization')]
class PosTablesTest extends CharacterizationTestCase
{
    use BuildsPosRecords;

    /** Tabelas criadas pelas migrations do M-103, na ordem de criação. */
    private const POS_TABLES = [
        'pos_materials', 'pos_filaments', 'pos_components', 'pos_products', 'pos_variants',
        'pos_variant_components', 'pos_cost_settings', 'pos_price_list', 'pos_bundles', 'pos_bundle_items',
        'pos_devices', 'pos_events', 'pos_stock_locations',
        'pos_sales', 'pos_sale_items', 'pos_payments', 'pos_payment_confirmations', 'pos_sale_voids',
        'pos_cash_entries', 'pos_stock_movements',
        'pos_processed_ops',
    ];

    private const POS_MIGRATIONS = [
        '2026_12_09_000001_create_pos_catalog_tables.php',
        '2026_12_09_000002_create_pos_device_and_event_tables.php',
        '2026_12_09_000003_create_pos_sale_and_stock_ledger_tables.php',
        '2026_12_09_000004_create_pos_processed_ops_table.php',
    ];

    public function test_cria_todas_as_tabelas_pos(): void
    {
        foreach (self::POS_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "Falta a tabela {$table}");
        }
    }

    public function test_migrations_do_pdv_so_criam_tabelas_pos_novas(): void
    {
        foreach (self::POS_MIGRATIONS as $file) {
            $source = (string) file_get_contents(database_path('migrations/'.$file));

            // Nenhuma tabela existente é alterada nem apagada: só Schema::create de pos_* e o drop delas no down()
            $this->assertStringNotContainsString('Schema::table(', $source, $file);
            $this->assertStringNotContainsString('Schema::rename(', $source, $file);
            $this->assertStringNotContainsString('DB::', $source, $file);
            preg_match_all("/Schema::(create|dropIfExists|drop)\\('([a-z_]+)'/", $source, $matches);
            $this->assertNotEmpty($matches[2], $file);
            foreach ($matches[2] as $table) {
                $this->assertStringStartsWith('pos_', $table, $file);
            }
            // FKs só para tabelas pos_*
            preg_match_all("/constrained\\('([a-z_]+)'\\)/", $source, $fks);
            foreach ($fks[1] as $table) {
                $this->assertStringStartsWith('pos_', $table, $file);
            }
        }
    }

    public function test_desfazer_as_migrations_apaga_so_as_tabelas_pos_e_refazer_funciona(): void
    {
        $before = $this->nonPosTables();
        $this->assertNotEmpty($before);

        // M-105: as migrations do PDV que vieram depois (sync) também saem; conta-se da primeira do M-103 em diante
        $pdvMigrations = array_filter(
            array_map('basename', (array) glob(database_path('migrations/*.php'))),
            fn (string $file): bool => strcmp($file, self::POS_MIGRATIONS[0]) >= 0,
        );
        Artisan::call('migrate:rollback', ['--step' => count($pdvMigrations), '--force' => true]);

        foreach (self::POS_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} continuou depois do rollback");
        }
        $this->assertSame($before, $this->nonPosTables());

        Artisan::call('migrate', ['--force' => true]);

        foreach (self::POS_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} não voltou");
        }
    }

    public function test_venda_do_celular_guarda_o_ulid_e_os_valores_como_vieram(): void
    {
        $this->createDevice();
        $this->createCatalog();
        $this->createWarehouse();
        $this->createSale();

        $sale = PosSale::query()->with(['items', 'payments'])->findOrFail(self::SALE_ID);

        $this->assertSame(self::SALE_ID, $sale->id);
        $this->assertSame('V-A-0001', $sale->short_code);
        $this->assertSame(3000, $sale->total_cents);
        $this->assertSame('2026-12-12 16:00:00.123', $sale->created_at->format('Y-m-d H:i:s.v'));
        $this->assertSame('2026-12-12 16:05:00.456', $sale->received_at->format('Y-m-d H:i:s.v'));
        $this->assertSame('UTC', $sale->created_at->getTimezone()->getName());

        $item = $sale->items->sole();
        $this->assertSame(2, $item->qty);
        $this->assertSame(1500, $item->unit_price_cents_snapshot);
        $this->assertSame(1_239_360, $item->unit_cost_micro_snapshot);

        $payment = $sale->payments->sole();
        $this->assertSame(2000, $payment->change_cents);

        $this->assertSame(-2, (int) DB::table('pos_stock_movements')->where('ref_id', self::SALE_ID)->sum('qty'));
        $this->assertSame(['vaquinha'], PosProduct::query()->findOrFail(self::PRODUCT_ID)->tags);
    }

    public function test_id_criado_no_servidor_e_ulid_em_maiusculas_como_o_do_celular(): void
    {
        $id = (new PosProduct)->newUniqueId();

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id);
    }

    public function test_short_code_repetido_e_recusado(): void
    {
        $this->createDevice();
        $this->createCatalog();
        $this->createWarehouse();
        $this->createSale();

        $this->expectException(QueryException::class);

        $this->createSale('01JEPDV0A0SA00000000000002', 'V-A-0001');
    }

    public function test_op_id_repetido_e_recusado(): void
    {
        $this->createDevice();
        $op = [
            'op_id' => '01JEPDV0A0QP00000000000001',
            'device_id' => self::DEVICE_ID,
            'entity' => 'sales',
            'entity_id' => self::SALE_ID,
            'op' => 'insert',
            'created_at' => self::PHONE_TIME,
        ];

        (new PosProcessedOp($op))->forceFill(['received_at' => self::SERVER_TIME])->save();
        $this->assertSame(1, PosProcessedOp::query()->count());

        try {
            (new PosProcessedOp($op))->forceFill(['received_at' => self::SERVER_TIME])->save();
            $this->fail('op_id repetido foi aceito');
        } catch (QueryException) {
            $this->assertSame(1, PosProcessedOp::query()->count());
        }
    }

    public function test_item_de_venda_com_variante_inexistente_e_recusado(): void
    {
        $this->createDevice();
        $this->createCatalog();
        $this->createWarehouse();
        $this->createSale();

        $this->expectException(QueryException::class);

        (new PosSaleItem([
            'id' => '01JEPDV0A0SA000000000000T2',
            'device_id' => self::DEVICE_ID,
            'sale_id' => self::SALE_ID,
            'variant_id' => '01JEPDV0A0VAR9999999999999',
            'qty' => 1,
            'unit_price_cents_snapshot' => 1500,
            'unit_cost_micro_snapshot' => 0,
            'created_at' => self::PHONE_TIME,
        ]))->forceFill(['received_at' => self::SERVER_TIME])->save();
    }

    public function test_campos_so_do_servidor_nao_entram_pelo_preenchimento_em_massa(): void
    {
        $device = new PosDevice([
            'revoked_at' => self::SERVER_TIME,
            'server_updated_at' => self::SERVER_TIME,
        ]);
        $sale = new PosSale(['received_at' => self::SERVER_TIME]);

        $this->assertNull($device->revoked_at);
        $this->assertNull($device->server_updated_at);
        $this->assertNull($sale->received_at);
    }

    /**
     * @return list<string>
     */
    private function nonPosTables(): array
    {
        $tables = array_map(
            fn (array $table): string => (string) $table['name'],
            Schema::getTables(),
        );
        $tables = array_values(array_filter($tables, fn (string $name): bool => ! str_starts_with($name, 'pos_')));
        sort($tables);

        return $tables;
    }
}
