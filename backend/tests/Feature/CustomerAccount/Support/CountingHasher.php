<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerAccount\Support;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;

/**
 * M-100: hasher de verdade que conta quantas vezes a senha (ou o token) foi conferida e quantos hashes novos
 * foram gerados. Cada check/make é um bcrypt: contar é a forma estável de provar "mesmo trabalho com e sem
 * conta" (medir milissegundos no teste seria instável).
 */
final class CountingHasher implements Hasher
{
    public int $checks = 0;

    public int $makes = 0;

    public function __construct(private readonly HashManager $inner) {}

    public static function install(): self
    {
        $counter = new self(app('hash'));
        app()->instance('hash', $counter);
        Hash::clearResolvedInstance('hash');
        app('auth')->forgetGuards();

        return $counter;
    }

    public function reset(): void
    {
        $this->checks = 0;
        $this->makes = 0;
    }

    public function info($hashedValue): array
    {
        return $this->inner->info($hashedValue);
    }

    public function make(#[\SensitiveParameter] $value, array $options = []): string
    {
        $this->makes++;

        return $this->inner->make($value, $options);
    }

    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        $this->checks++;

        return $this->inner->check($value, $hashedValue, $options);
    }

    public function needsRehash($hashedValue, array $options = []): bool
    {
        return $this->inner->needsRehash($hashedValue, $options);
    }

    /**
     * isHashed, verifyConfiguration etc. (usados pelo cast `hashed`) seguem para o HashManager.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
