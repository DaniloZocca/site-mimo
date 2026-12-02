<?php

declare(strict_types=1);

/*
 * M-97: cancelamento automático de pedido não pago. Desligado por padrão: depois do deploy, rode
 * `php artisan mimoo:cancelar-pedidos-nao-pagos --dry-run`, confira a lista e só então ligue no .env.
 */
return [
    'auto_cancel_enabled' => filter_var(env('MIMOO_AUTO_CANCEL_ENABLED', false), FILTER_VALIDATE_BOOL),
];
