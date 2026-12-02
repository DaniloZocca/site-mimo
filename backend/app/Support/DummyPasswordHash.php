<?php

declare(strict_types=1);

namespace App\Support;

/**
 * M-100: hash bcrypt de mentira para conferir uma senha (ou um token) quando a conta não existe, para que
 * "sem conta" e "com conta" façam o mesmo trabalho e respondam no mesmo tempo.
 *
 * O texto é fixo no código (nada persiste entre requisições no PHP: gerar com Hash::make a cada chamada
 * custaria um bcrypt a mais e inverteria a diferença). Só o custo vem do BCRYPT_ROUNDS da config, porque o
 * tempo do password_verify depende só do custo gravado no hash. Os 53 caracteres (sal + hash) são de uma
 * senha aleatória descartada: nenhuma senha conhecida confere com ele.
 */
final class DummyPasswordHash
{
    private const SALT_AND_HASH = 'bt3sP5QLyv8uMTJE5QT2PO6fW4.Rgn3ZcubsuPdKZsNctvqUNeT/G';

    public static function forConfiguredCost(): string
    {
        $rounds = (int) config('hashing.bcrypt.rounds', 12);

        return sprintf('$2y$%02d$', $rounds).self::SALT_AND_HASH;
    }
}
