# Backend Laravel — convenções

- `declare(strict_types=1);` em todo arquivo PHP novo.
- Exceção (M-103, decisão do Zocca): as tabelas `pos_*` do Mimoo PDV (app de vendas em feiras) usam id **ULID** de 26 caracteres gerado no celular e models em `app/Models/Pos` (base `PosModel`, datas UTC com milissegundos pelo cast `UtcDateTime`, sem timestamps automáticos). As tabelas de evento (venda, item, pagamento, confirmação, estorno, caixa, movimentação de estoque, operação processada) usam `Concerns\AppendOnly`: nunca UPDATE/DELETE, nem em massa; não escreva nelas por `DB::table` ou `toBase()`.
- Sync do PDV (M-105): rotas `api/pos/*` autenticadas pelo token do aparelho (`AuthenticatePosDevice`, só o SHA-256 em `pos_devices.token_hash`; sem Sanctum). Toda escrita do celular passa pelo `PosSyncPushService` (regras em `PosSyncSchema`); cadastro gravado pelo servidor ou painel atualiza `server_updated_at` e `server_updated_by` (null = painel), senão o pull não leva a mudança e o conflito não é detectado.
- Models com `HasVersion4Uuids` (UUID ordenado v4, `Str::orderedUuid()`, igual aos IDs já gravados); não use `HasUuids`, que desde o Laravel 12 gera UUID v7. PKs e FKs `uuid`. Colunas monetárias `*_cents` inteiras.
- DTOs readonly em `app/DTOs` (ver `CheckoutOrderDTO`). Controllers finos: validação em FormRequest (`app/Http/Requests`), lógica em `app/Services`, saída em `app/Http/Resources`.
- Enums em `app/Enums` implementam `HasLabel/HasColor/HasIcon` do Filament; labels em pt-BR.
- Erros de domínio viram exceções próprias em `app/Exceptions` (ver `InvalidOrderStatusTransitionException`).
- E-mails/notificações: listeners/jobs `ShouldQueue`, disparados após commit.
- Filament Resources (`app/Filament/Resources`) nunca editam `total_cents`, `shipping_cost_cents` nem snapshots de `OrderItem`; mudança de status pelo `ProductionWorkflowService`.
- Testes: PHPUnit em `tests/Feature` (Pest não instalado). Testes novos de comportamento: estender `Tests\Feature\Characterization\Support\CharacterizationTestCase` (SQLite `:memory:` com trava, `Http::preventStrayRequests()`, tempo congelado, config fixa). Nunca chamar API real: `Http::fake()` para Melhor Envio; para o Mercado Pago use `FakeMercadoPagoHttpClient` (o SDK não passa pelo `Http`). ViaCEP é chamado só pelo front (`src/hooks/useViaCep.js`).
- Bug conhecido corrigido: apague o teste `characterization` que afirmava o comportamento antigo e mova o gêmeo de `tests/Feature/KnownBugs` para `Characterization` (grupo `characterization`); atualize `docs/known-bugs.md`.
- Validação: não existe `lang/pt_BR`; toda regra que o usuário vê precisa de mensagem própria em `messages()` (no Laravel 11 o `Rule\Enum` ignorava a chave `campo.enum`; no 12 passou a usá-la, então só crie essa chave se quiser trocar a mensagem que o cliente vê).
- Formatação: `vendor/bin/pint --dirty` (roda automaticamente por hook após editar .php).
- Nunca leia nem edite `.env`; use `.env.example` como referência de chaves.
