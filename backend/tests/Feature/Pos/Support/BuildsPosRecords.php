<?php

declare(strict_types=1);

namespace Tests\Feature\Pos\Support;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosMaterial;
use App\Models\Pos\PosPayment;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use App\Models\Pos\PosStockLocation;
use App\Models\Pos\PosStockMovement;
use App\Models\Pos\PosVariant;

/**
 * Registros do Mimoo PDV como o celular os manda: ids ULID em maiúsculas gerados no aparelho e datas em
 * UTC com milissegundos. Os ids são fixos para o teste conferir que o servidor guarda o id do celular.
 */
trait BuildsPosRecords
{
    protected const DEVICE_ID = '01JEPDV0A0DEV0000000000001';

    protected const PRODUCT_ID = '01JEPDV0A0PRD0000000000001';

    protected const VARIANT_ID = '01JEPDV0A0VAR0000000000001';

    protected const LOCATION_ID = '01JEPDV0A0WH00000000000001';

    protected const SALE_ID = '01JEPDV0A0SA00000000000001';

    protected const PHONE_TIME = '2026-12-12T16:00:00.123Z';

    protected const SERVER_TIME = '2026-12-12 16:05:00.456';

    protected function createDevice(string $id = self::DEVICE_ID, string $letter = 'A'): PosDevice
    {
        return PosDevice::query()->create([
            'id' => $id,
            'device_id' => $id,
            'name' => 'Celular '.$letter,
            'letter' => $letter,
            'role' => 'owner',
            'last_sale_seq' => 0,
            'created_at' => self::PHONE_TIME,
            'updated_at' => self::PHONE_TIME,
        ]);
    }

    protected function createCatalog(): PosVariant
    {
        PosMaterial::query()->create([
            'id' => '01JEPDV0A0MAT0000000000001',
            'device_id' => self::DEVICE_ID,
            'name' => 'PLA Silk',
            'created_at' => self::PHONE_TIME,
            'updated_at' => self::PHONE_TIME,
        ]);

        PosProduct::query()->create([
            'id' => self::PRODUCT_ID,
            'device_id' => self::DEVICE_ID,
            'code' => 'CH001',
            'name' => 'Chaveiro Vaquinha',
            'short_name' => 'Chaveiro Vaquinha',
            'category' => 'Chaveiros',
            'tags' => ['vaquinha'],
            'status' => 'active',
            'sort_order' => 1,
            'created_at' => self::PHONE_TIME,
            'updated_at' => self::PHONE_TIME,
        ]);

        return PosVariant::query()->create([
            'id' => self::VARIANT_ID,
            'device_id' => self::DEVICE_ID,
            'product_id' => self::PRODUCT_ID,
            'sku' => 'CH001-ROSA',
            'color_label' => 'Rosa',
            'swatch' => ['#FF85B2'],
            'weight_mg' => 12_500,
            'print_seconds' => 3_600,
            'assembly_minutes' => 5,
            'active' => true,
            'created_at' => self::PHONE_TIME,
            'updated_at' => self::PHONE_TIME,
        ]);
    }

    protected function createWarehouse(): PosStockLocation
    {
        return PosStockLocation::query()->create([
            'id' => self::LOCATION_ID,
            'device_id' => self::DEVICE_ID,
            'type' => 'warehouse',
            'name' => 'Ateliê',
            'created_at' => self::PHONE_TIME,
            'updated_at' => self::PHONE_TIME,
        ]);
    }

    /**
     * Venda de 2 chaveiros a R$ 15,00 em dinheiro (recebeu R$ 50,00, troco R$ 20,00), com o item, o
     * pagamento e a baixa no estoque, como o `registerSale` do app grava numa transação.
     */
    protected function createSale(string $saleId = self::SALE_ID, string $shortCode = 'V-A-0001'): PosSale
    {
        $sale = new PosSale([
            'id' => $saleId,
            'device_id' => self::DEVICE_ID,
            'short_code' => $shortCode,
            'subtotal_cents' => 3000,
            'discount_cents' => 0,
            'total_cents' => 3000,
            'created_at' => self::PHONE_TIME,
        ]);
        $sale->forceFill(['received_at' => self::SERVER_TIME])->save();

        $item = new PosSaleItem([
            'id' => substr($saleId, 0, 24).'T1',
            'device_id' => self::DEVICE_ID,
            'sale_id' => $saleId,
            'variant_id' => self::VARIANT_ID,
            'qty' => 2,
            'unit_price_cents_snapshot' => 1500,
            'unit_cost_micro_snapshot' => 1_239_360,
            'discount_cents' => 0,
            'created_at' => self::PHONE_TIME,
        ]);
        $item->forceFill(['received_at' => self::SERVER_TIME])->save();

        $payment = new PosPayment([
            'id' => substr($saleId, 0, 24).'P1',
            'device_id' => self::DEVICE_ID,
            'sale_id' => $saleId,
            'method' => 'cash',
            'amount_cents' => 3000,
            'received_cents' => 5000,
            'change_cents' => 2000,
            'status' => 'confirmed',
            'created_at' => self::PHONE_TIME,
        ]);
        $payment->forceFill(['received_at' => self::SERVER_TIME])->save();

        $movement = new PosStockMovement([
            'id' => substr($saleId, 0, 24).'M1',
            'device_id' => self::DEVICE_ID,
            'variant_id' => self::VARIANT_ID,
            'location_id' => self::LOCATION_ID,
            'qty' => -2,
            'type' => 'sale',
            'ref_type' => 'sale',
            'ref_id' => $saleId,
            'created_at' => self::PHONE_TIME,
        ]);
        $movement->forceFill(['received_at' => self::SERVER_TIME])->save();

        return $sale;
    }
}
