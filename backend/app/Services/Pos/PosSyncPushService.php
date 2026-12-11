<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosDivergence;
use App\Models\Pos\PosEvent;
use App\Models\Pos\PosModel;
use App\Models\Pos\PosProcessedOp;
use App\Models\Pos\PosStockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * M-105 (Mimoo PDV, passo 2.2): aplica o lote do outbox do celular (`POST /api/pos/sync/push`).
 *
 * Cada operação, na ordem do lote, numa transação própria junto com a linha de `pos_processed_ops`:
 * - `op_id` já aplicado → `duplicates` (nada é gravado de novo);
 * - dado malformado, `device_id` de outro aparelho, operação proibida → recusa não-retentável;
 * - referência que ainda não chegou → recusa retentável (`missing_reference`);
 * - cadastro mudado por outra origem depois da versão que o celular conhecia → recusa `conflict`;
 * - fato offline que contraria o servidor → aceito, com uma linha em `pos_divergences`.
 */
final class PosSyncPushService
{
    /**
     * @param  list<array<string, mixed>>  $ops
     * @return array{accepted: list<string>, duplicates: list<string>, rejected: list<array<string, mixed>>, server_time: string}
     */
    public function push(PosDevice $device, array $ops): array
    {
        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach ($ops as $op) {
            $result = $this->applyWithRetry($device, $op);

            match ($result['status']) {
                'accepted' => $accepted[] = $op['op_id'],
                'duplicate' => $duplicates[] = $op['op_id'],
                default => $rejected[] = array_filter([
                    'op_id' => $op['op_id'],
                    'reason' => $result['reason'],
                    'retryable' => $result['retryable'],
                    'fields' => ($result['fields'] ?? []) === [] ? null : $result['fields'],
                ], fn (mixed $value): bool => $value !== null),
            };
        }

        return [
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
            'server_time' => PosSyncTime::iso(PosSyncTime::now()),
        ];
    }

    /**
     * @param  array<string, mixed>  $op
     * @return array{status: string, reason?: string, retryable?: bool, fields?: list<string>}
     */
    private function applyWithRetry(PosDevice $device, array $op): array
    {
        try {
            return DB::transaction(fn (): array => $this->apply($device, $op), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Mesmo op_id gravado por um push simultâneo, ou um único (short_code, estorno da venda) já usado
            if ($this->alreadyProcessed($device, $op['op_id']) !== null) {
                return ['status' => 'duplicate'];
            }

            return $this->reject('unique_violation', false);
        }
    }

    /**
     * @param  array<string, mixed>  $op
     * @return array{status: string, reason?: string, retryable?: bool, fields?: list<string>}
     */
    private function apply(PosDevice $device, array $op): array
    {
        $processed = $this->alreadyProcessed($device, $op['op_id']);
        if ($processed === true) {
            return ['status' => 'duplicate'];
        }
        if ($processed === false) {
            return $this->reject('op_id_taken', false);
        }

        $entity = $op['entity'];
        if (! PosSyncSchema::has($entity)) {
            return $this->reject('unknown_entity', false);
        }

        $payload = PosSyncSchema::normalize($entity, $op['payload']);
        if (($payload['id'] ?? null) !== $op['entity_id']) {
            return $this->reject('invalid_payload', false, ['id']);
        }

        $unknown = array_values(array_diff(array_keys($payload), PosSyncSchema::fields($entity)));
        if ($unknown !== []) {
            return $this->reject('unknown_fields', false, $unknown);
        }

        $now = PosSyncTime::now();
        $kind = PosSyncSchema::kind($entity);

        $result = match (true) {
            $entity === 'devices' => $this->applyDevice($device, $op, $payload, $now),
            $kind === PosSyncSchema::EVENT && $op['op'] === 'insert' => $this->insert($device, $op, $payload, $now),
            $kind === PosSyncSchema::EVENT => $this->reject('op_not_allowed', false),
            $op['op'] === 'insert' => $this->insert($device, $op, $payload, $now),
            default => $this->updateCatalog($device, $op, $payload, $now),
        };

        if ($result['status'] !== 'accepted') {
            return $result;
        }

        $record = new PosProcessedOp([
            'op_id' => $op['op_id'],
            'device_id' => $device->id,
            'entity' => $entity,
            'entity_id' => $op['entity_id'],
            'op' => $op['op'],
            'created_at' => $op['created_at'],
        ]);
        $record->forceFill(['received_at' => $now])->save();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array{status: string, reason?: string, retryable?: bool, fields?: list<string>}
     */
    private function insert(PosDevice $device, array $op, array $payload, CarbonImmutable $now): array
    {
        $entity = $op['entity'];

        if (($payload['device_id'] ?? null) !== $device->id) {
            return $this->reject('device_mismatch', false, ['device_id']);
        }

        $model = PosSyncSchema::model($entity);
        $invalid = $this->validate($entity, $payload);
        if ($invalid !== null) {
            return $invalid;
        }

        if ($model::query()->whereKey($payload['id'])->exists()) {
            return $this->reject('already_exists', false);
        }

        $missing = $this->missingReferences($entity, $payload);
        if ($missing !== []) {
            return $this->reject('missing_reference', true, $missing);
        }

        /** @var PosModel $row */
        $row = new $model($payload);
        $serverColumn = PosSyncSchema::kind($entity) === PosSyncSchema::EVENT
            ? ['received_at' => $now]
            : ['server_updated_at' => $now, 'server_updated_by' => $device->id];
        $row->forceFill($serverColumn)->save();

        $this->recordDivergences($device, $op, $row);

        return ['status' => 'accepted'];
    }

    /**
     * Update parcial ou delete (soft) de cadastro, com o controle de versão do ajuste 2 do Zocca: se outra
     * origem (painel ou outro aparelho) gravou depois do `base_server_updated_at` que o celular conhecia, não
     * sobrescreve e responde `conflict`; o próximo pull traz a versão do servidor.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $patch
     * @return array{status: string, reason?: string, retryable?: bool, fields?: list<string>}
     */
    private function updateCatalog(PosDevice $device, array $op, array $patch, CarbonImmutable $now): array
    {
        $entity = $op['entity'];
        $model = PosSyncSchema::model($entity);

        if (array_key_exists('device_id', $patch) || array_key_exists('created_at', $patch)) {
            return $this->reject('invalid_payload', false, array_values(array_intersect(
                ['device_id', 'created_at'],
                array_keys($patch),
            )));
        }
        if (! isset($patch['updated_at'])) {
            return $this->reject('invalid_payload', false, ['updated_at']);
        }

        /** @var PosModel|null $row */
        $row = $model::query()->whereKey($op['entity_id'])->first();
        if ($row === null) {
            return $this->reject('missing_reference', true, ['id']);
        }

        if ($this->changedElsewhere($device, $row, $op['base_server_updated_at'] ?? null)) {
            return $this->reject('conflict', false);
        }

        if ($op['op'] === 'delete') {
            $patch = ['id' => $patch['id'], 'updated_at' => $patch['updated_at'], 'deleted_at' => $patch['deleted_at'] ?? $patch['updated_at']];
        }

        $merged = array_merge($this->current($row, $entity), $patch);
        $invalid = $this->validate($entity, $merged);
        if ($invalid !== null) {
            return $invalid;
        }

        $missing = $this->missingReferences($entity, $patch);
        if ($missing !== []) {
            return $this->reject('missing_reference', true, $missing);
        }

        $row->fill($patch)->forceFill(['server_updated_at' => $now, 'server_updated_by' => $device->id])->save();

        $this->recordDivergences($device, $op, $row);

        return ['status' => 'accepted'];
    }

    /**
     * `devices`: o celular só atualiza a própria linha e só `last_sale_seq` (o maior número vence: o servidor
     * nunca volta a sequência das vendas). Aparelho novo entra pelo pareamento, não pelo push.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $patch
     * @return array{status: string, reason?: string, retryable?: bool, fields?: list<string>}
     */
    private function applyDevice(PosDevice $device, array $op, array $patch, CarbonImmutable $now): array
    {
        if ($op['op'] !== 'update' || $op['entity_id'] !== $device->id) {
            return $this->reject('op_not_allowed', false);
        }

        $extra = array_values(array_diff(array_keys($patch), ['id', 'last_sale_seq', 'updated_at']));
        if ($extra !== []) {
            return $this->reject('invalid_payload', false, $extra);
        }

        $errors = Validator::make($patch, [
            'last_sale_seq' => ['required', 'integer:strict', 'min:0'],
            'updated_at' => ['required', PosSyncSchema::ISO],
        ]);
        if ($errors->fails()) {
            return $this->reject('invalid_payload', false, array_keys($errors->errors()->toArray()));
        }

        $device->refresh();
        if ($patch['last_sale_seq'] > $device->last_sale_seq) {
            $device->forceFill([
                'last_sale_seq' => $patch['last_sale_seq'],
                'updated_at' => $patch['updated_at'],
                'server_updated_at' => $now,
                'server_updated_by' => $device->id,
            ])->save();
        }

        return ['status' => 'accepted'];
    }

    private function changedElsewhere(PosDevice $device, PosModel $row, mixed $base): bool
    {
        $serverUpdatedAt = $row->getAttribute('server_updated_at');
        if ($serverUpdatedAt === null || $row->getAttribute('server_updated_by') === $device->id) {
            return false;
        }

        if (! is_string($base) || $base === '') {
            return true;
        }

        return PosSyncTime::parse($base)->lessThan($serverUpdatedAt);
    }

    /**
     * Divergências do ajuste 1 do Zocca: o fato já aconteceu no celular, então entra; o painel resolve.
     *
     * @param  array<string, mixed>  $op
     */
    private function recordDivergences(PosDevice $device, array $op, PosModel $row): void
    {
        $entity = $op['entity'];
        $divergences = [];

        if ($entity === 'events' && $row->getAttribute('status') === 'open') {
            $others = PosEvent::query()
                ->where('device_id', $row->getAttribute('device_id'))
                ->where('status', 'open')
                ->whereNull('deleted_at')
                ->whereKeyNot($row->getKey())
                ->pluck('id')
                ->all();
            if ($others !== []) {
                $divergences[] = [PosDivergence::SECOND_OPEN_EVENT, ['open_event_ids' => $others]];
            }
        }

        if ($entity === 'sales' && $row->getAttribute('event_id') !== null) {
            $status = PosEvent::query()->whereKey($row->getAttribute('event_id'))->value('status');
            if ($status === 'closed') {
                $divergences[] = [PosDivergence::SALE_IN_CLOSED_EVENT, ['event_id' => $row->getAttribute('event_id')]];
            }
        }

        if ($entity === 'stock_movements' && $row->getAttribute('qty') < 0) {
            $balance = (int) PosStockMovement::query()
                ->where('variant_id', $row->getAttribute('variant_id'))
                ->where('location_id', $row->getAttribute('location_id'))
                ->sum('qty');
            if ($balance < 0) {
                $divergences[] = [PosDivergence::NEGATIVE_STOCK, [
                    'variant_id' => $row->getAttribute('variant_id'),
                    'location_id' => $row->getAttribute('location_id'),
                    'balance' => $balance,
                ]];
            }
        }

        foreach ($divergences as [$kind, $detail]) {
            PosDivergence::query()->create([
                'device_id' => $device->id,
                'kind' => $kind,
                'entity' => $entity,
                'entity_id' => $row->getKey(),
                'op_id' => $op['op_id'],
                'detail' => $detail,
                'created_at' => PosSyncTime::now(),
            ]);
        }
    }

    /**
     * `true` = este aparelho já mandou; `false` = o op_id é de outro aparelho; `null` = novo.
     */
    private function alreadyProcessed(PosDevice $device, string $opId): ?bool
    {
        $owner = PosProcessedOp::query()->whereKey($opId)->value('device_id');

        return $owner === null ? null : $owner === $device->id;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{status: string, reason: string, retryable: bool, fields: list<string>}|null
     */
    private function validate(string $entity, array $record): ?array
    {
        $validator = Validator::make($record, PosSyncSchema::rules($entity));
        if ($validator->fails()) {
            $fields = array_values(array_unique(array_map(
                fn (string $key): string => explode('.', $key)[0],
                array_keys($validator->errors()->toArray()),
            )));

            return $this->reject('invalid_payload', false, $fields);
        }

        $arithmetic = PosSyncSchema::arithmeticErrors($entity, $record);
        if ($arithmetic !== []) {
            return $this->reject('invalid_payload', false, $arithmetic);
        }

        return null;
    }

    /**
     * Referências preenchidas que ainda não existem no servidor (o registro pai pode estar num lote seguinte).
     *
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    private function missingReferences(string $entity, array $record): array
    {
        $missing = [];
        foreach (PosSyncSchema::refs($entity) as $field => $target) {
            $id = $record[$field] ?? null;
            if (is_string($id) && ! PosSyncSchema::model($target)::query()->whereKey($id)->exists()) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * Registro do servidor nos nomes e formatos que o celular manda (datas ISO, listas, inteiros).
     *
     * @return array<string, mixed>
     */
    private function current(PosModel $row, string $entity): array
    {
        $current = [];
        foreach (PosSyncSchema::fields($entity) as $field) {
            $current[$field] = PosSyncTime::exportValue($row->getAttribute($field));
        }

        return $current;
    }

    /**
     * @param  list<string>  $fields
     * @return array{status: string, reason: string, retryable: bool, fields: list<string>}
     */
    private function reject(string $reason, bool $retryable, array $fields = []): array
    {
        return ['status' => 'rejected', 'reason' => $reason, 'retryable' => $retryable, 'fields' => $fields];
    }
}
