# Runbook — excluir a conta de um cliente (pedido de exclusão, LGPD)

Desde o M-98 o cliente exclui a conta sozinho: na Área do Cliente, "Excluir minha conta", confirmando a senha
(`DELETE /api/conta`, `CustomerAccountDeletionService`). Este roteiro é para quem pede por e-mail (esqueceu a senha,
perdeu o acesso ou prefere assim): a Política de Privacidade diz que o pedido vem **do e-mail da própria conta** e
que a resposta sai em até 15 dias. O painel não lista contas, então a exclusão é feita à mão com
`docs/consultas/m-41-excluir-conta-cliente.sql`, que apaga o mesmo que o botão do site. O SQL é coberto por
`tests/Feature/LegalPages/ExcluirContaClienteTest.php`.

## O que é apagado e o que fica

| Apagado | Fica |
|---|---|
| Cadastro (`customers`: nome, e-mail, senha com hash) | Pedidos (`orders`, `order_items`, `order_payments`, `production_logs`) com o mesmo e-mail |
| Token de "nova senha" (`customer_password_reset_tokens`) | |
| Sessões de login (`sessions`), o que desloga o cliente em todo aparelho | |

E-mail de conta que ainda estava na fila (confirmação, nova senha, aviso de cadastro) leva o endereço no `payload` de
`jobs` até sair; se o envio falhar, fica em `failed_jobs` e é apagado em 7 dias (M-54). É o mesmo risco já aceito do
token de nova senha na fila (ver "Decisões pendentes" do `docs/coordenacao.md`).

Os pedidos ficam pela obrigação fiscal e de defesa do consumidor, como a política explica. Se o cliente criar outra
conta com o mesmo e-mail depois, os pedidos voltam a aparecer em "Meus pedidos" quando ele confirmar o e-mail.

## Passo a passo

1. **Confira quem pediu.** O e-mail com o pedido precisa ter vindo do mesmo endereço da conta. Se veio de outro
   endereço, responda pedindo que o cliente escreva do e-mail da conta e não exclua nada.
2. **Anote só o necessário.** No chamado ou na planilha, anote a data do pedido e a data da exclusão. Não copie o
   e-mail do cliente para o terminal do servidor, para o histórico do shell nem para mensagens de chat.
3. **Rode o SQL** no banco de produção (MariaDB, pelo phpMyAdmin do hPanel ou pelo cliente `mariadb` no SSH): abra
   `docs/consultas/m-41-excluir-conta-cliente.sql`, troque todos os `EMAIL_DA_CONTA` pelo e-mail da conta e rode o
   arquivo inteiro. A última consulta precisa mostrar `contas_restantes = 0`.
   - Se mostrar `1`, alguma linha não foi trocada: rode `ROLLBACK;` no lugar do `COMMIT;` e revise.
   - Se o `DELETE FROM customers` disser `0 linhas afetadas`, não havia conta com esse e-mail: responda ao cliente que não
     existe conta (os pedidos sem conta não são apagados por este roteiro).
4. **Responda ao cliente** em até 15 dias contados do pedido: a conta foi excluída e os pedidos já feitos ficam
   guardados pelo prazo legal.
