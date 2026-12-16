<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\PosPanelValidationException;
use App\Models\Pos\PosCostSetting;
use App\Models\Pos\PosDevice;
use App\Models\Pos\PosDivergence;
use App\Models\Pos\PosDivergenceResolution;
use App\Models\Pos\PosModel;
use App\Models\Pos\PosPrice;
use App\Models\Pos\PosVariant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * M-106 (Mimoo PDV, passo 2.4): toda escrita do painel Filament nas tabelas `pos_*`.
 *
 * - O painel é um "aparelho" fixo (`PANEL_DEVICE_ID`, letra Z, sem token): cadastro criado aqui leva esse
 *   `device_id`, e a linha dele em `pos_devices` nasce antes do primeiro cadastro, 1 ms antes, para o pull a
 *   levar antes (o SQLite do celular tem FK `device_id → devices`). Não pareia nem aparece para bloquear.
 * - Toda gravação passa pelas mesmas regras do push (`PosSyncSchema`) e marca `server_updated_at` = agora e
 *   `server_updated_by` = null: o pull leva a mudança e o update antigo de um celular vira `conflict`.
 * - Preço de venda e parâmetros de custo nunca são editados: cada mudança é uma linha nova.
 */
final class PosPanel
{
    /** ULID fixo do painel (válido no Crockford, maiúsculas, como os do celular). */
    public const PANEL_DEVICE_ID = '01JEPA1NE1000000000000000Z';

    public const PANEL_LETTER = 'Z';

    public static function isPanel(?string $deviceId): bool
    {
        return $deviceId === self::PANEL_DEVICE_ID;
    }

    /** Garante a linha do painel em `pos_devices` (idempotente). */
    public function panelDevice(?CarbonImmutable $now = null): PosDevice
    {
        $existing = PosDevice::query()->find(self::PANEL_DEVICE_ID);
        if ($existing !== null) {
            return $existing;
        }

        $at = ($now ?? PosSyncTime::now())->subMillisecond();
        $iso = PosSyncTime::iso($at);
        $device = new PosDevice([
            'id' => self::PANEL_DEVICE_ID,
            'device_id' => self::PANEL_DEVICE_ID,
            'name' => 'Painel',
            'letter' => self::PANEL_LETTER,
            'role' => 'owner',
            'last_sale_seq' => 0,
            'created_at' => $iso,
            'updated_at' => $iso,
        ]);
        $device->forceFill(['server_updated_at' => $at, 'server_updated_by' => null])->save();

        return $device;
    }

    /**
     * Cria um cadastro (`entity` = nome do sync: `products`, `variants`…). `$data` traz só os campos do
     * formulário; id, `device_id` e datas vêm daqui.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(string $entity, array $data): PosModel
    {
        return DB::transaction(function () use ($entity, $data): PosModel {
            $now = PosSyncTime::now();
            $this->panelDevice($now);
            $iso = PosSyncTime::iso($now);

            $record = array_merge($this->defaults($entity), $data, [
                'id' => strtoupper((string) Str::ulid()),
                'device_id' => self::PANEL_DEVICE_ID,
                'created_at' => $iso,
                'updated_at' => $iso,
                'deleted_at' => null,
            ]);
            $this->validate($entity, $record);

            $model = PosSyncSchema::model($entity);
            /** @var PosModel $row */
            $row = new $model($record);
            $row->forceFill(['server_updated_at' => $now, 'server_updated_by' => null])->save();

            return $row;
        });
    }

    /**
     * Atualiza um cadastro (de qualquer origem). `device_id`, `created_at` e o id não mudam.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $entity, PosModel $row, array $data): PosModel
    {
        return DB::transaction(function () use ($entity, $row, $data): PosModel {
            $now = PosSyncTime::now();
            unset($data['id'], $data['device_id'], $data['created_at']);
            $data['updated_at'] = PosSyncTime::iso($now);

            $current = [];
            foreach (PosSyncSchema::fields($entity) as $field) {
                $current[$field] = PosSyncTime::exportValue($row->getAttribute($field));
            }
            $this->validate($entity, array_merge($current, $data));

            $row->fill($data)->forceFill(['server_updated_at' => $now, 'server_updated_by' => null])->save();

            return $row;
        });
    }

    /** Preço novo da variação: linha nova em `pos_price_list` valendo a partir de agora (o app usa o mais recente). */
    public function newPrice(PosVariant $variant, int $cents): PosPrice
    {
        /** @var PosPrice */
        return $this->create('price_list', [
            'variant_id' => $variant->getKey(),
            'sale_price_cents' => $cents,
            'valid_from' => PosSyncTime::iso(PosSyncTime::now()),
            'valid_to' => null,
        ]);
    }

    /**
     * Parâmetros de custo novos: linha nova valendo a partir de agora.
     *
     * @param  array{kwh_price_micro: int, printer_kwh_per_hour_milli: int, labor_per_hour_cents: int, default_margin_bp: int}  $values
     */
    public function newCostSettings(array $values): PosCostSetting
    {
        /** @var PosCostSetting */
        return $this->create('cost_settings', $values + ['valid_from' => PosSyncTime::iso(PosSyncTime::now())]);
    }

    /** Bloqueia um celular (o painel não é bloqueável). */
    public function revoke(PosDevice $device): bool
    {
        if (self::isPanel((string) $device->getKey()) || $device->revoked_at !== null) {
            return false;
        }

        return PosDevice::query()->whereKey($device->getKey())->whereNull('revoked_at')
            ->update(['revoked_at' => PosSyncTime::storage(PosSyncTime::now())]) === 1;
    }

    /** Marca a divergência como resolvida (linha nova; a divergência não muda). Já resolvida = false. */
    public function resolveDivergence(PosDivergence $divergence, string $note, ?int $userId): bool
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw new PosPanelValidationException(['note']);
        }
        if (PosDivergenceResolution::query()->where('divergence_id', $divergence->getKey())->exists()) {
            return false;
        }

        PosDivergenceResolution::query()->create([
            'divergence_id' => $divergence->getKey(),
            'note' => $note,
            'resolved_by' => $userId,
            'created_at' => PosSyncTime::now(),
        ]);

        return true;
    }

    /**
     * Campos que o formulário pode omitir (o celular sempre manda todos).
     *
     * @return array<string, mixed>
     */
    private function defaults(string $entity): array
    {
        return match ($entity) {
            'filaments' => ['active' => true],
            'products' => ['tags' => [], 'photo_path' => null, 'status' => 'active', 'sort_order' => 0, 'note' => null],
            'variants' => [
                'size' => null, 'color_label' => null, 'swatch' => [], 'filament_id' => null, 'weight_mg' => 0,
                'print_seconds' => 0, 'assembly_minutes' => 0, 'packaging_id' => null, 'barcode' => null, 'active' => true,
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function validate(string $entity, array $record): void
    {
        $validator = Validator::make($record, PosSyncSchema::rules($entity));
        $fields = $validator->fails() ? array_keys($validator->errors()->toArray()) : [];
        $fields = array_merge($fields, PosSyncSchema::arithmeticErrors($entity, $record));

        foreach (PosSyncSchema::refs($entity) as $field => $target) {
            $id = $record[$field] ?? null;
            if ($id !== null && ! PosSyncSchema::model($target)::query()->whereKey($id)->exists()) {
                $fields[] = $field;
            }
        }

        if ($fields !== []) {
            throw new PosPanelValidationException(array_values(array_unique(array_map(
                fn (string $key): string => explode('.', $key)[0],
                $fields,
            ))));
        }
    }
}
