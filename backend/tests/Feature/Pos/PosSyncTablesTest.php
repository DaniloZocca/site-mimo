<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Exceptions\AppendOnlyViolationException;
use App\Models\Pos\PosDivergence;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-105: a migration do sync só mexe em tabelas `pos_*` (ainda sem deploy) e a de divergências é só de
 * inserção.
 */
#[Group('characterization')]
class PosSyncTablesTest extends CharacterizationTestCase
{
    use PosSyncClient;

    private const MIGRATION = '2026_12_09_000005_create_pos_sync_tables.php';

    public function test_migration_do_sync_so_toca_tabelas_pos(): void
    {
        $source = (string) file_get_contents(database_path('migrations/'.self::MIGRATION));

        preg_match_all("/Schema::(create|table|dropIfExists)\\('([a-z_]+)'/", $source, $matches);
        preg_match_all("/'(pos_[a-z_]+)'/", $source, $listed);
        $this->assertNotEmpty($matches[2]);
        foreach ([...$matches[2], ...$listed[1]] as $table) {
            $this->assertStringStartsWith('pos_', $table);
        }
    }

    public function test_colunas_novas_do_sync(): void
    {
        $this->assertTrue(Schema::hasColumn('pos_devices', 'token_hash'));
        foreach (['pos_materials', 'pos_products', 'pos_variants', 'pos_price_list', 'pos_events', 'pos_devices'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'server_updated_by'), $table);
        }
        $this->assertFalse(Schema::hasColumn('pos_sales', 'server_updated_by'));
        $this->assertTrue(Schema::hasTable('pos_pairing_codes'));
        $this->assertTrue(Schema::hasTable('pos_divergences'));
    }

    public function test_divergencia_e_so_de_insercao(): void
    {
        $this->pair();
        $divergence = PosDivergence::query()->create([
            'device_id' => self::PHONE_A, 'kind' => PosDivergence::NEGATIVE_STOCK, 'entity' => 'stock_movements',
            'entity_id' => self::ulid('MV', 1), 'op_id' => self::ulid('QP', 1), 'detail' => ['balance' => -1],
            'created_at' => '2026-09-23T15:00:00.000Z',
        ]);

        $this->expectException(AppendOnlyViolationException::class);
        $divergence->delete();
    }
}
