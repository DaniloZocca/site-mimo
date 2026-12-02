<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * M-99 (S8): a raiz da API redireciona para a loja e não mostra
     * a página padrão do Laravel com as versões do framework e do PHP.
     */
    public function test_the_api_root_redirects_to_the_store_without_versions(): void
    {
        config(['app.frontend_url' => 'https://loja.exemplo.test']);

        $response = $this->get('/');

        $response->assertStatus(302);
        $response->assertRedirect('https://loja.exemplo.test');
        $this->assertStringNotContainsString('Laravel v', (string) $response->getContent());
        $this->assertStringNotContainsString('PHP v', (string) $response->getContent());
        $this->assertStringNotContainsString(PHP_VERSION, (string) $response->getContent());
    }
}
