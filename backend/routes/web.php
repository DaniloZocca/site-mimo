<?php

use Illuminate\Support\Facades\Route;

// M-99 (S8): a raiz da API não mostra página própria (a welcome do Laravel exibia as
// versões do Laravel e do PHP); quem abrir api.mimoolab.com.br vai para a loja.
Route::get('/', function () {
    return redirect()->away((string) config('app.frontend_url'));
});
