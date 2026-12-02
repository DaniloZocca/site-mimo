<?php

declare(strict_types=1);

namespace App\Http;

use App\Http\Middleware\LimitApiRequestBody;
use Illuminate\Http\Request as BaseRequest;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * M-81: a requisição de entrada (`public/index.php`). O `createFromBase` do Laravel decodifica o JSON inteiro antes
 * de qualquer middleware: um corpo de 50 MB com milhões de chaves esgotava os 512 MB de memória antes do limite da
 * API. Para `/api/*` acima do teto, a requisição é montada **sem** decodificar o corpo; o `LimitApiRequestBody`
 * (depois do CORS) responde o 413. Dentro do limite, é igual ao `createFromBase` original.
 */
class Request extends BaseRequest
{
    public static function createFromBase(SymfonyRequest $request)
    {
        if (! LimitApiRequestBody::exceedsApiLimit($request)) {
            return parent::createFromBase($request);
        }

        // Igual ao parent::createFromBase, sem o bloco que decodifica o JSON.
        $newRequest = new static(
            $request->query->all(), $request->request->all(), $request->attributes->all(),
            $request->cookies->all(), (new static)->filterFiles($request->files->all()) ?? [], $request->server->all()
        );

        $newRequest->headers->replace($request->headers->all());

        $newRequest->content = $request->content;

        return $newRequest;
    }
}
