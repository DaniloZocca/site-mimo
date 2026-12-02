<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Customer;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Password;

/**
 * M-100 (S9): o "Esqueci minha senha" faz o trabalho aqui, na fila, e não na requisição: a rota responde no
 * mesmo tempo com e sem conta. Faz o mesmo que o PasswordBroker::sendResetLink (mesma conta, mesmo limite de
 * um link por minuto, mesmo e-mail), sem o Timebox dele, que aqui só seguraria a fila à toa.
 *
 * ShouldBeEncrypted: o e-mail digitado fica criptografado na tabela jobs (e na failed_jobs, se falhar).
 */
class SendCustomerPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        #[\SensitiveParameter]
        public readonly string $email,
    ) {}

    public function handle(): void
    {
        $broker = Password::broker('customers');

        $customer = $broker->getUser(['email' => $this->email]);

        if (! $customer instanceof Customer || $broker->getRepository()->recentlyCreatedToken($customer)) {
            return;
        }

        $customer->sendPasswordResetNotification($broker->createToken($customer));

        event(new PasswordResetLinkSent($customer));
    }
}
