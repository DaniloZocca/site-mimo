<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Pos\PosBundle;
use App\Models\Pos\PosBundleItem;
use App\Models\Pos\PosCashEntry;
use App\Models\Pos\PosComponent;
use App\Models\Pos\PosCostSetting;
use App\Models\Pos\PosDevice;
use App\Models\Pos\PosEvent;
use App\Models\Pos\PosFilament;
use App\Models\Pos\PosMaterial;
use App\Models\Pos\PosModel;
use App\Models\Pos\PosPayment;
use App\Models\Pos\PosPaymentConfirmation;
use App\Models\Pos\PosPrice;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use App\Models\Pos\PosSaleVoid;
use App\Models\Pos\PosStockLocation;
use App\Models\Pos\PosStockMovement;
use App\Models\Pos\PosVariant;
use App\Models\Pos\PosVariantComponent;
use Illuminate\Validation\Rule;

/**
 * M-105 (Mimoo PDV): as tabelas que o sync conhece, com o nome do celular (`sales`, sem o `pos_`), o model,
 * o tipo (cadastro ou evento), as referências e as regras do CONTEXTO §6 do app. No celular elas são CHECKs e
 * gatilhos do SQLite; no MariaDB ficaram de fora (D-37) e viram esta validação do push.
 *
 * Só recusa dado malformado (tipo, obrigatório, conta que não fecha). Fato que contraria o servidor (saldo
 * negativo, segunda feira aberta, venda em feira fechada) é aceito e vira divergência no `PosSyncPushService`.
 */
final class PosSyncSchema
{
    public const CATALOG = 'catalog';

    public const EVENT = 'event';

    /** ULID em maiúsculas, como o `IdGen` do app gera (a ordem do pull compara o id byte a byte). */
    public const ULID = 'regex:/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

    /** Data e hora como o `Clock` do app grava (`toISOString`: UTC, milissegundos, `Z`). */
    public const ISO = 'date_format:Y-m-d\\TH:i:s.v\\Z';

    /**
     * Na ordem das dependências (o pai antes do filho): é o desempate do pull entre tabelas no mesmo
     * milissegundo. Tabela nova entra depois das que ela referencia.
     */
    private const ENTITIES = [
        'materials' => [PosMaterial::class, self::CATALOG],
        'filaments' => [PosFilament::class, self::CATALOG],
        'components' => [PosComponent::class, self::CATALOG],
        'products' => [PosProduct::class, self::CATALOG],
        'variants' => [PosVariant::class, self::CATALOG],
        'variant_components' => [PosVariantComponent::class, self::CATALOG],
        'cost_settings' => [PosCostSetting::class, self::CATALOG],
        'price_list' => [PosPrice::class, self::CATALOG],
        'bundles' => [PosBundle::class, self::CATALOG],
        'bundle_items' => [PosBundleItem::class, self::CATALOG],
        'devices' => [PosDevice::class, self::CATALOG],
        'events' => [PosEvent::class, self::CATALOG],
        'stock_locations' => [PosStockLocation::class, self::CATALOG],
        'sales' => [PosSale::class, self::EVENT],
        'sale_items' => [PosSaleItem::class, self::EVENT],
        'payments' => [PosPayment::class, self::EVENT],
        'payment_confirmations' => [PosPaymentConfirmation::class, self::EVENT],
        'sale_voids' => [PosSaleVoid::class, self::EVENT],
        'cash_entries' => [PosCashEntry::class, self::EVENT],
        'stock_movements' => [PosStockMovement::class, self::EVENT],
    ];

    /** Campo => entidade referenciada. Referência que ainda não chegou é recusa retentável. */
    private const REFS = [
        'filaments' => ['material_id' => 'materials'],
        'variants' => ['product_id' => 'products', 'filament_id' => 'filaments', 'packaging_id' => 'components'],
        'variant_components' => ['variant_id' => 'variants', 'component_id' => 'components'],
        'price_list' => ['variant_id' => 'variants'],
        'bundle_items' => ['bundle_id' => 'bundles', 'variant_id' => 'variants'],
        'stock_locations' => ['event_id' => 'events', 'holder_device_id' => 'devices'],
        'sales' => ['event_id' => 'events'],
        'sale_items' => ['sale_id' => 'sales', 'variant_id' => 'variants', 'bundle_id' => 'bundles'],
        'payments' => ['sale_id' => 'sales'],
        'payment_confirmations' => ['payment_id' => 'payments'],
        'sale_voids' => ['sale_id' => 'sales'],
        'cash_entries' => ['event_id' => 'events'],
        'stock_movements' => ['variant_id' => 'variants', 'location_id' => 'stock_locations'],
    ];

    /** Colunas JSON que o celular pode mandar como lista ou como o texto JSON da lista. */
    private const JSON_LISTS = ['products' => ['tags'], 'variants' => ['swatch']];

    public static function has(string $entity): bool
    {
        return isset(self::ENTITIES[$entity]);
    }

    /**
     * @return list<string>
     */
    public static function entities(): array
    {
        return array_keys(self::ENTITIES);
    }

    /**
     * @return class-string<PosModel>
     */
    public static function model(string $entity): string
    {
        return self::ENTITIES[$entity][0];
    }

    public static function kind(string $entity): string
    {
        return self::ENTITIES[$entity][1];
    }

    public static function table(string $entity): string
    {
        return 'pos_'.$entity;
    }

    /**
     * @return array<string, string>
     */
    public static function refs(string $entity): array
    {
        return self::REFS[$entity] ?? [];
    }

    /**
     * Campos que o celular manda: o `$fillable` do model (o mesmo nome das colunas do SQLite do app).
     *
     * @return list<string>
     */
    public static function fields(string $entity): array
    {
        $model = self::model($entity);

        return array_values((new $model)->getFillable());
    }

    /**
     * Lista JSON mandada como texto (`'["a"]'`, como o SQLite guarda) vira lista; o resto fica como veio.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function normalize(string $entity, array $record): array
    {
        foreach (self::JSON_LISTS[$entity] ?? [] as $field) {
            if (isset($record[$field]) && is_string($record[$field])) {
                $decoded = json_decode($record[$field], true);
                if (is_array($decoded)) {
                    $record[$field] = $decoded;
                }
            }
        }

        return $record;
    }

    /**
     * Regras do registro inteiro (no update, o registro do servidor com o patch por cima).
     *
     * @return array<string, mixed>
     */
    public static function rules(string $entity): array
    {
        $int = ['required', 'integer:strict'];
        $nonNegative = ['required', 'integer:strict', 'min:0'];
        $positive = ['required', 'integer:strict', 'min:1'];
        $text = fn (int $max): array => ['required', 'string', 'max:'.$max];
        $optionalText = fn (int $max): array => ['nullable', 'string', 'max:'.$max];
        $ref = ['required', self::ULID];
        $optionalRef = ['nullable', self::ULID];
        $bool = ['required', 'boolean'];

        $common = [
            'id' => ['required', self::ULID],
            'device_id' => ['required', self::ULID],
            'created_at' => ['required', self::ISO],
        ];
        if (self::kind($entity) === self::CATALOG) {
            $common += [
                'updated_at' => ['required', self::ISO],
                'deleted_at' => ['nullable', self::ISO],
            ];
        }

        $specific = match ($entity) {
            'materials' => ['name' => $text(100)],
            'filaments' => [
                'material_id' => $ref,
                'brand' => $text(100),
                'color' => $text(100),
                'price_per_kg_cents' => $nonNegative,
                'active' => $bool,
            ],
            'components' => [
                'name' => $text(100),
                'kind' => ['required', Rule::in(['part', 'packaging'])],
                'unit_cost_micro' => $nonNegative,
            ],
            'products' => [
                'code' => $text(30),
                'name' => $text(150),
                'short_name' => $text(22),
                'category' => $text(60),
                'tags' => ['present', 'array', 'list'],
                'tags.*' => ['string', 'max:60'],
                'photo_path' => $optionalText(255),
                'status' => ['required', Rule::in(['active', 'paused', 'archived'])],
                'sort_order' => $int,
                'note' => ['nullable', 'string', 'max:2000'],
            ],
            'variants' => [
                'product_id' => $ref,
                'sku' => $text(60),
                'size' => ['nullable', Rule::in(['P', 'M', 'G'])],
                'color_label' => $optionalText(100),
                'swatch' => ['present', 'array', 'list', 'max:3'],
                'swatch.*' => ['string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'filament_id' => $optionalRef,
                'weight_mg' => $nonNegative,
                'print_seconds' => $nonNegative,
                'assembly_minutes' => $nonNegative,
                'packaging_id' => $optionalRef,
                'barcode' => $optionalText(60),
                'active' => $bool,
            ],
            'variant_components' => ['variant_id' => $ref, 'component_id' => $ref, 'qty' => $positive],
            'cost_settings' => [
                'kwh_price_micro' => $nonNegative,
                'printer_kwh_per_hour_milli' => $nonNegative,
                'labor_per_hour_cents' => $nonNegative,
                'default_margin_bp' => $nonNegative,
                'valid_from' => ['required', self::ISO],
            ],
            'price_list' => [
                'variant_id' => $ref,
                'sale_price_cents' => $nonNegative,
                'valid_from' => ['required', self::ISO],
                'valid_to' => ['nullable', self::ISO, 'after:valid_from'],
            ],
            'bundles' => ['name' => $text(100), 'price_cents' => $nonNegative],
            'bundle_items' => ['bundle_id' => $ref, 'variant_id' => $ref, 'qty' => $positive],
            'devices' => [
                'name' => $text(100),
                'letter' => ['required', 'string', 'regex:/^[A-Z]$/'],
                'role' => ['required', Rule::in(['owner', 'helper'])],
                'last_sale_seq' => $nonNegative,
            ],
            'events' => [
                'name' => $text(150),
                'venue' => $optionalText(150),
                'city' => $optionalText(100),
                'starts_on' => ['required', 'date_format:Y-m-d'],
                'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
                'booth_cost_cents' => $nonNegative,
                'travel_cost_cents' => $nonNegative,
                'status' => ['required', Rule::in(['planned', 'open', 'closed'])],
            ],
            'stock_locations' => [
                'type' => ['required', Rule::in(['warehouse', 'event', 'device'])],
                'name' => $text(150),
                'event_id' => ['nullable', self::ULID, 'required_if:type,event', 'prohibited_unless:type,event'],
                'holder_device_id' => ['nullable', self::ULID, 'required_if:type,device', 'prohibited_unless:type,device'],
            ],
            'sales' => [
                'short_code' => ['required', 'string', 'max:20', 'regex:/^V-[A-Z]-[0-9]{4,}$/'],
                'event_id' => $optionalRef,
                'customer_origin' => $optionalText(100),
                'subtotal_cents' => $nonNegative,
                'discount_cents' => $nonNegative,
                'total_cents' => $nonNegative,
                'discount_reason' => $optionalText(200),
            ],
            'sale_items' => [
                'sale_id' => $ref,
                'variant_id' => $ref,
                'bundle_id' => $optionalRef,
                'qty' => $positive,
                'unit_price_cents_snapshot' => $nonNegative,
                'unit_cost_micro_snapshot' => $nonNegative,
                'discount_cents' => $nonNegative,
            ],
            'payments' => [
                'sale_id' => $ref,
                'method' => ['required', Rule::in(['cash', 'pix_static', 'card_machine', 'other'])],
                'card_type' => [
                    'nullable', Rule::in(['debit', 'credit']),
                    'required_if:method,card_machine', 'prohibited_unless:method,card_machine',
                ],
                'amount_cents' => $positive,
                'received_cents' => ['nullable', 'integer:strict', 'required_if:method,cash', 'prohibited_unless:method,cash'],
                'change_cents' => ['nullable', 'integer:strict', 'required_if:method,cash', 'prohibited_unless:method,cash'],
                'bank_account' => $optionalText(100),
                'card_brand' => $optionalText(40),
                'installments' => ['nullable', 'integer:strict', 'min:1', 'prohibited_unless:card_type,credit'],
                'external_ref' => $optionalText(100),
                'status' => ['required', Rule::in(['confirmed', 'pending_confirmation'])],
            ],
            'payment_confirmations' => ['payment_id' => $ref, 'note' => $optionalText(200)],
            'sale_voids' => ['sale_id' => $ref, 'reason' => $text(200)],
            'cash_entries' => [
                'type' => $text(30),
                'amount_cents' => $int,
                'bank_account' => $optionalText(100),
                'note' => $optionalText(200),
                'event_id' => $optionalRef,
            ],
            'stock_movements' => [
                'variant_id' => $ref,
                'location_id' => $ref,
                'qty' => ['required', 'integer:strict', 'not_in:0'],
                'type' => ['required', Rule::in([
                    'production_in', 'allocate_out', 'allocate_in', 'sale', 'sale_void',
                    'adjust', 'return_out', 'return_in', 'loss',
                ])],
                'ref_type' => $optionalText(30),
                'ref_id' => $optionalRef,
                'reason' => ['nullable', 'string', 'max:200', 'required_if:type,adjust,loss'],
            ],
        };

        return $common + $specific;
    }

    /**
     * Contas que as regras declarativas não cobrem (CHECKs entre colunas do SQLite do app). Devolve os
     * campos que não fecham.
     *
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public static function arithmeticErrors(string $entity, array $record): array
    {
        if ($entity === 'sales'
            && $record['total_cents'] !== $record['subtotal_cents'] - $record['discount_cents']) {
            return ['total_cents'];
        }

        if ($entity === 'payments' && $record['method'] === 'cash') {
            if ($record['received_cents'] < $record['amount_cents']) {
                return ['received_cents'];
            }
            if ($record['change_cents'] !== $record['received_cents'] - $record['amount_cents']) {
                return ['change_cents'];
            }
        }

        return [];
    }
}
