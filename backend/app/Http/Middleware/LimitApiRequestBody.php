<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * M-81: limite próprio e pequeno para o corpo das rotas `/api/*` (checkout, frete, rastreio, conta e webhook).
 *
 * O `.user.ini` deixa o PHP aceitar 55 MB (fotos do painel), e o Laravel decodifica o JSON inteiro nos filtros
 * globais (`TrimStrings`/`ConvertEmptyStringsToNull`) antes de a rota rodar: um corpo grande cheio de chaves
 * prendia o processo até o 422. Este middleware fica no lugar do `ValidatePostSize` (mesma posição: depois do
 * CORS, para a loja ler a mensagem, e antes desses filtros) e faz o que ele fazia, mais o teto da API.
 * O painel e o upload de fotos (`/admin`, `/livewire/*`) seguem só com o `post_max_size`.
 */
class LimitApiRequestBody extends ValidatePostSize
{
    /**
     * 128 KB. O maior checkout real (50 linhas com tamanho, nome e endereço no máximo, só com emoji, cartão com
     * parcelas) dá ~16 KB; um de 50 linhas comum, ~11 KB. Medido no PR: 128 KB de chaves extras dentro das 50
     * linhas chegam ao 422 em ~50 ms (contra ~20 ms de um pedido normal); o custo cresce em linha reta com o tamanho.
     */
    public const MAX_API_BODY_BYTES = 131072;

    public const MESSAGE = 'O pedido enviado é grande demais. Atualize a página e tente de novo; se continuar, fale com a gente.';

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next)
    {
        if ($request->is('api/*') && $this->exceedsApiLimit($request)) {
            return response()->json([
                'code' => 'payload_too_large',
                'message' => self::MESSAGE,
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        return parent::handle($request, $next);
    }

    private function exceedsApiLimit(Request $request): bool
    {
        // Pelo cabeçalho, sem ler o corpo.
        $declared = $request->server('CONTENT_LENGTH');
        if (is_numeric($declared) && (int) $declared > self::MAX_API_BODY_BYTES) {
            return true;
        }

        // Sem Content-Length (envio em pedaços) ou com um valor menor que o real: mede o corpo cru, antes de
        // qualquer decodificação. O conteúdo fica guardado no Request; a rota não lê de novo.
        return strlen((string) $request->getContent()) > self::MAX_API_BODY_BYTES;
    }
}
