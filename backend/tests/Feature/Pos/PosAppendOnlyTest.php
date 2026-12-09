<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Exceptions\AppendOnlyViolationException;
use App\Models\Pos\Concerns\AppendOnly;
use App\Models\Pos\PosCashEntry;
use App\Models\Pos\PosPayment;
use App\Models\Pos\PosPaymentConfirmation;
use App\Models\Pos\PosProcessedOp;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use App\Models\Pos\PosSaleVoid;
use App\Models\Pos\PosStockMovement;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\BuildsPosRecords;

/**
 * M-103 (Mimoo PDV, passo 2.1): venda, item, pagamento, confirmação de Pix, estorno, caixa, movimentação de
 * estoque e operação processada são só de inserção. Estorno e ajuste são registros novos; nenhum caminho
 * do Eloquent altera ou apaga um registro, nem pelo model nem em massa pelo builder (pedido do Zocca).
 */
#[Group('characterization')]
class PosAppendOnlyTest extends CharacterizationTestCase
{
    use BuildsPosRecords;

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function appendOnlyModels(): array
    {
        return [
            'PosSale' => [PosSale::class],
            'PosSaleItem' => [PosSaleItem::class],
            'PosPayment' => [PosPayment::class],
            'PosPaymentConfirmation' => [PosPaymentConfirmation::class],
            'PosSaleVoid' => [PosSaleVoid::class],
            'PosCashEntry' => [PosCashEntry::class],
            'PosStockMovement' => [PosStockMovement::class],
            'PosProcessedOp' => [PosProcessedOp::class],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('appendOnlyModels')]
    public function test_tabela_de_evento_usa_append_only(string $modelClass): void
    {
        $this->assertContains(AppendOnly::class, class_uses_recursive($modelClass));
    }

    /**
     * Cada forma de alterar ou apagar uma venda gravada, pelo model e em massa pelo builder.
     *
     * @return array<string, array{Closure(PosSale): mixed}>
     */
    public static function blockedWrites(): array
    {
        return [
            'save() com campo alterado' => [function (PosSale $sale): mixed {
                $sale->total_cents = 1;

                return $sale->save();
            }],
            'update() no model' => [fn (PosSale $sale): mixed => $sale->update(['total_cents' => 1])],
            'delete() no model' => [fn (PosSale $sale): mixed => $sale->delete()],
            'forceDelete() no model' => [fn (PosSale $sale): mixed => $sale->forceDelete()],
            'touch() no model' => [fn (PosSale $sale): mixed => $sale->touch()],
            'increment() no model' => [fn (PosSale $sale): mixed => $sale->increment('total_cents')],
            'query()->update()' => [fn (): mixed => PosSale::query()->update(['total_cents' => 1])],
            'where()->update()' => [fn (): mixed => PosSale::query()->where('short_code', 'V-A-0001')->update(['total_cents' => 1])],
            'query()->delete()' => [fn (): mixed => PosSale::query()->delete()],
            'where()->delete()' => [fn (): mixed => PosSale::query()->whereKey(self::SALE_ID)->delete()],
            'query()->forceDelete()' => [fn (): mixed => PosSale::query()->forceDelete()],
            'query()->increment()' => [fn (): mixed => PosSale::query()->increment('total_cents')],
            'query()->decrement()' => [fn (): mixed => PosSale::query()->decrement('total_cents')],
            'query()->incrementEach()' => [fn (): mixed => PosSale::query()->incrementEach(['total_cents' => 1])],
            'query()->decrementEach()' => [fn (): mixed => PosSale::query()->decrementEach(['total_cents' => 1])],
            'query()->touch()' => [fn (): mixed => PosSale::query()->touch()],
            'query()->upsert()' => [fn (): mixed => PosSale::query()->upsert(
                [['id' => self::SALE_ID, 'short_code' => 'V-A-0001', 'device_id' => self::DEVICE_ID, 'subtotal_cents' => 1, 'total_cents' => 1, 'created_at' => self::PHONE_TIME, 'received_at' => self::SERVER_TIME]],
                ['id'],
                ['total_cents'],
            )],
            'query()->updateOrInsert()' => [fn (): mixed => PosSale::query()->updateOrInsert(['id' => self::SALE_ID], ['total_cents' => 1])],
            'query()->truncate()' => [fn (): mixed => PosSale::query()->truncate()],
            'Model::truncate()' => [fn (): mixed => PosSale::truncate()],
            'Model::destroy()' => [fn (): mixed => PosSale::destroy(self::SALE_ID)],
            'updateOrCreate() existente' => [fn (): mixed => PosSale::query()->updateOrCreate(['id' => self::SALE_ID], ['total_cents' => 1])],
        ];
    }

    /**
     * @param  Closure(PosSale): mixed  $write
     */
    #[DataProvider('blockedWrites')]
    public function test_alterar_ou_apagar_venda_gravada_e_recusado(Closure $write): void
    {
        $this->createDevice();
        $this->createCatalog();
        $this->createWarehouse();
        $sale = $this->createSale();
        $before = $this->snapshot();

        try {
            $write($sale);
            $this->fail('A escrita foi aceita numa tabela só de inserção');
        } catch (AppendOnlyViolationException $e) {
            $this->assertStringContainsString('pos_sales', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('appendOnlyModels')]
    public function test_update_e_delete_em_massa_sao_recusados_em_toda_tabela_de_evento(string $modelClass): void
    {
        foreach (['update', 'delete'] as $method) {
            try {
                $method === 'update'
                    ? $modelClass::query()->update(['created_at' => self::PHONE_TIME])
                    : $modelClass::query()->delete();
                $this->fail("{$modelClass}::query()->{$method}() foi aceito");
            } catch (AppendOnlyViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_inserir_e_ler_continuam_funcionando(): void
    {
        $this->createDevice();
        $this->createCatalog();
        $this->createWarehouse();
        $this->createSale();

        // Estorno é um registro novo, não um UPDATE na venda
        (new PosSaleVoid([
            'id' => '01JEPDV0A0SA000000000000V1',
            'device_id' => self::DEVICE_ID,
            'sale_id' => self::SALE_ID,
            'reason' => 'Cliente desistiu',
            'created_at' => self::PHONE_TIME,
        ]))->forceFill(['received_at' => self::SERVER_TIME])->save();

        $this->assertSame(1, PosSale::query()->count());
        $this->assertSame('Cliente desistiu', PosSale::query()->findOrFail(self::SALE_ID)->void?->reason);
    }

    public function test_cadastro_continua_editavel(): void
    {
        $this->createDevice();
        $this->createCatalog();

        $product = PosProduct::query()->findOrFail(self::PRODUCT_ID);
        $product->update(['name' => 'Chaveiro Vaquinha Rosa']);
        PosProduct::query()->whereKey(self::PRODUCT_ID)->update(['sort_order' => 2]);

        $product->refresh();
        $this->assertSame('Chaveiro Vaquinha Rosa', $product->name);
        $this->assertSame(2, $product->sort_order);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $tables = ['pos_sales', 'pos_sale_items', 'pos_payments', 'pos_stock_movements'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }
}
