<?php

declare(strict_types=1);

namespace App\Models\Pos;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * M-103: base das tabelas `pos_*` do Mimoo PDV (app de vendas em feiras, repositório
 * app-mimoo-vendas-fisicas). Exceções às convenções do site, decididas pelo Zocca:
 * - id ULID de 26 caracteres, gerado no celular (que vende sem internet) e guardado como veio; o que o
 *   servidor criar ganha ULID em maiúsculas, igual ao do celular (o `HasUlids` do Laravel gera minúsculas);
 * - sem `timestamps` automáticos: `created_at`/`updated_at` são a hora do celular (UTC, milissegundos);
 *   `received_at` e `server_updated_at` são do servidor e ficam fora do `$fillable` (só `forceFill`).
 */
abstract class PosModel extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function newUniqueId(): string
    {
        return (string) Str::ulid();
    }
}
