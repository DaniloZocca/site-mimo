<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Conta;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conta\ForgotPasswordRequest;
use App\Http\Requests\Conta\ResetPasswordRequest;
use App\Jobs\SendCustomerPasswordResetLink;
use App\Models\Customer;
use App\Support\DummyPasswordHash;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M-26: "Esqueci minha senha" e troca de senha pelo link do e-mail (broker `customers`).
 */
class PasswordResetController extends Controller
{
    private const INVALID_LINK_MESSAGE = 'Este link de nova senha não vale mais. Peça outro.';

    /**
     * Resposta igual para e-mail com e sem conta (e para o limite do broker), para não revelar quem é cliente.
     * M-100: o trabalho (achar a conta, gerar o token, enfileirar o e-mail) vai para a fila; aqui só se
     * enfileira o job, o mesmo nos dois casos, e a resposta leva o mesmo tempo.
     */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        try {
            SendCustomerPasswordResetLink::dispatch(Customer::normalizeEmail((string) $request->validated('email')));
        } catch (Throwable $e) {
            // Mesma resposta mesmo sem fila. O log leva só a classe (sem o e-mail nem a mensagem da exceção).
            Log::error('Falha ao enfileirar o pedido de nova senha da conta de cliente.', ['exception' => $e::class]);
        }

        return response()->json([
            'message' => 'Se este e-mail tiver conta, enviamos um link para criar uma nova senha. Confira a caixa de entrada e o spam.',
        ], 202);
    }

    /**
     * Troca a senha e gera um novo remember_token. As outras sessões caem no próximo acesso
     * (middleware auth.session compara o hash da senha guardado na sessão).
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $email = Customer::normalizeEmail((string) $request->validated('email'));
        $token = (string) $request->validated('token');

        if (! $this->tokenMatchesInConstantTime($email, $token)) {
            throw ValidationException::withMessages(['token' => self::INVALID_LINK_MESSAGE]);
        }

        $status = Password::broker('customers')->reset(
            [
                'email' => $email,
                'token' => $token,
                'password' => (string) $request->validated('password'),
            ],
            function (Customer $customer, string $password): void {
                $customer->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => self::INVALID_LINK_MESSAGE]);
        }

        return response()->json(['message' => 'Senha nova criada! Agora é só entrar. 🐮']);
    }

    /**
     * M-100 (S9): o broker só confere o token (bcrypt) quando a conta existe e tem pedido de nova senha; sem
     * conta, ou sem pedido, responde mais rápido, e o tempo revelaria quem é cliente. Aqui todo caso faz
     * exatamente uma conferência: contra o token guardado para o e-mail, ou contra o hash de mentira quando
     * não há pedido (nem conta), dentro do mesmo Timebox do Laravel. Só o token que confere segue para o
     * broker, que confere de novo com a validade de 60 minutos e troca a senha.
     */
    private function tokenMatchesInConstantTime(string $email, #[\SensitiveParameter] string $token): bool
    {
        return (new Timebox)->call(function (Timebox $timebox) use ($email, $token): bool {
            $stored = DB::table((string) config('auth.passwords.customers.table'))
                ->where('email', $email)
                ->value('token');

            $hash = is_string($stored) && $stored !== '' ? $stored : DummyPasswordHash::forConfiguredCost();

            if (Hash::check($token, $hash)) {
                $timebox->returnEarly();

                return true;
            }

            return false;
        }, (int) config('auth.timebox_duration', 200000));
    }
}
