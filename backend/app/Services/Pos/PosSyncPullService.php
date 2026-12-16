<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\InvalidPosCheckpointException;
use App\Models\Pos\PosDevice;
use App\Models\Pos\PosModel;
use Illuminate\Database\Eloquent\Builder;

/**
 * M-105 (Mimoo PDV, passo 2.2): o que mudou no servidor desde o checkpoint (`GET /api/pos/sync/pull`).
 *
 * Uma fila só, ordenada por (horário do servidor, tabela, id): `received_at` nos eventos e
 * `server_updated_at` no cadastro. O checkpoint é a última posição entregue, opaco para o celular
 * (base64url de JSON) e nunca o relógio dele. Linhas do mesmo milissegundo em tabelas diferentes se
 * desempatam pela tabela, na ordem das dependências do `PosSyncSchema` (a venda antes do item e do
 * pagamento, o produto antes da variação), e depois pelo id.
 *
 * - Eventos criados pelo próprio aparelho não voltam para ele (ele já os tem).
 * - Cadastro volta sempre, inclusive o do próprio aparelho: é como ele recebe o `server_updated_at`
 *   (a versão que vai no `base_server_updated_at` do próximo update).
 * - Só lê até 2 s atrás: uma transação que gravou com horário anterior e fechou depois não é pulada.
 */
final class PosSyncPullService
{
    public const MAX_LIMIT = 500;

    public const SAFETY_WINDOW_MS = 2000;

    /**
     * @return array{changes: array<string, array{upserted: list<array<string, mixed>>, deleted: list<string>}>, checkpoint: string|null, has_more: bool, server_time: string}
     */
    public function pull(PosDevice $device, ?string $checkpoint, int $limit): array
    {
        $after = $checkpoint === null || $checkpoint === '' ? null : self::decode($checkpoint);
        $now = PosSyncTime::now();
        $cutoff = PosSyncTime::storage($now->subMilliseconds(self::SAFETY_WINDOW_MS));

        $positions = [];
        foreach (PosSyncSchema::entities() as $entity) {
            foreach ($this->positions($device, $entity, $after, $cutoff, $limit + 1) as $position) {
                $positions[] = $position;
            }
        }

        usort($positions, fn (array $a, array $b): int => [$a['t'], self::rank($a['tb']), $a['id']] <=> [$b['t'], self::rank($b['tb']), $b['id']]);
        $hasMore = count($positions) > $limit;
        $page = array_slice($positions, 0, $limit);

        $idsByEntity = [];
        foreach ($page as $position) {
            $idsByEntity[$position['entity']][] = $position['id'];
        }

        $changes = [];
        foreach ($idsByEntity as $entity => $ids) {
            $changes[$entity] = $this->export($entity, $ids);
        }

        $last = $page === [] ? null : end($page);

        return [
            'changes' => $changes,
            'checkpoint' => $last === null ? ($checkpoint === '' ? null : $checkpoint) : self::encode($last),
            'has_more' => $hasMore,
            'server_time' => PosSyncTime::iso($now),
        ];
    }

    /**
     * @param  array{t: string, tb: string, id: string}|null  $after
     * @return list<array{t: string, tb: string, id: string, entity: string}>
     */
    private function positions(PosDevice $device, string $entity, ?array $after, string $cutoff, int $limit): array
    {
        $table = PosSyncSchema::table($entity);
        $event = PosSyncSchema::kind($entity) === PosSyncSchema::EVENT;
        $column = $event ? 'received_at' : 'server_updated_at';

        /** @var Builder<PosModel> $query */
        $query = PosSyncSchema::model($entity)::query()
            ->select(['id', $column])
            ->whereNotNull($column)
            ->where($column, '<=', $cutoff);

        if ($event) {
            $query->where('device_id', '!=', $device->id);
        }

        if ($after !== null) {
            $comparison = self::rank($table) <=> self::rank($after['tb']);
            if ($comparison > 0) {
                $query->where($column, '>=', $after['t']);
            } elseif ($comparison < 0) {
                $query->where($column, '>', $after['t']);
            } else {
                $query->where(fn (Builder $q) => $q
                    ->where($column, '>', $after['t'])
                    ->orWhere(fn (Builder $same) => $same->where($column, $after['t'])->where('id', '>', $after['id'])));
            }
        }

        return $query->orderBy($column)->orderBy('id')->limit($limit)->toBase()->get()
            ->map(fn (object $row): array => [
                't' => PosSyncTime::storage(PosSyncTime::parse((string) $row->{$column})),
                'tb' => $table,
                'id' => (string) $row->id,
                'entity' => $entity,
            ])->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array{upserted: list<array<string, mixed>>, deleted: list<string>}
     */
    private function export(string $entity, array $ids): array
    {
        $upserted = [];
        $deleted = [];
        $catalog = PosSyncSchema::kind($entity) === PosSyncSchema::CATALOG;

        $rows = PosSyncSchema::model($entity)::query()->whereKey($ids)->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($catalog && $row->getAttribute('deleted_at') !== null) {
                $deleted[] = (string) $row->getKey();

                continue;
            }

            $record = [];
            foreach (PosSyncSchema::fields($entity) as $field) {
                $record[$field] = PosSyncTime::exportValue($row->getAttribute($field));
            }
            if ($catalog) {
                $record['server_updated_at'] = PosSyncTime::exportValue($row->getAttribute('server_updated_at'));
            }
            $upserted[] = $record;
        }

        return ['upserted' => $upserted, 'deleted' => $deleted];
    }

    /** Posição da tabela na ordem das dependências (desempate do mesmo milissegundo). */
    private static function rank(string $table): int
    {
        return (int) array_search($table, array_map(PosSyncSchema::table(...), PosSyncSchema::entities()), true);
    }

    /**
     * @param  array{t: string, tb: string, id: string}  $position
     */
    private static function encode(array $position): string
    {
        $json = json_encode(['t' => $position['t'], 'tb' => $position['tb'], 'id' => $position['id']], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{t: string, tb: string, id: string}
     */
    private static function decode(string $checkpoint): array
    {
        $json = base64_decode(strtr($checkpoint, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);

        if (! is_array($data)
            || ! is_string($data['t'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', $data['t']) !== 1
            || ! is_string($data['tb'] ?? null) || ! in_array($data['tb'], array_map(PosSyncSchema::table(...), PosSyncSchema::entities()), true)
            || ! is_string($data['id'] ?? null) || preg_match('/^[0-9A-Za-z]{26}$/', $data['id']) !== 1) {
            throw new InvalidPosCheckpointException;
        }

        return ['t' => $data['t'], 'tb' => $data['tb'], 'id' => $data['id']];
    }
}
