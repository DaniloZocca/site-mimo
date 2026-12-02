<?php

declare(strict_types=1);

namespace App\Auth;

use App\Support\DummyPasswordHash;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * M-100 (S9): o login não revela pelo tempo de resposta se um e-mail tem conta.
 *
 * O Laravel só confere a senha (bcrypt) quando acha a conta; sem conta ele responde mais rápido. Aqui, quando
 * a busca com senha não acha ninguém, a senha digitada é conferida contra um hash de mentira com o mesmo custo
 * (um check, nenhum make): os dois casos fazem um SELECT e um bcrypt, dentro do Timebox do SessionGuard.
 * Usado pelos provedores `customers` (conta da loja) e `users` (painel) no config/auth.php.
 */
class TimingSafeEloquentUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        $user = parent::retrieveByCredentials($credentials);

        if ($user === null && array_key_exists('password', $credentials)) {
            $this->hasher->check((string) $credentials['password'], DummyPasswordHash::forConfiguredCost());
        }

        return $user;
    }
}
