# Deploy na Hostinger (M-50)

Roteiro do primeiro deploy e da rotina de atualização. Plano aprovado pelo Zocca em 2026-11-10
(`/mnt/project-files/planos/m-50-deploy-hostinger.md`). Quem executa é o Zocca: as threads não têm acesso ao
servidor nem ao `.env`.

- Loja: `https://mimoolab.com.br` (build do Vite pelo **Web App** da Hostinger, plano Unlimited/ex-Business).
- API e painel: `https://api.mimoolab.com.br` (painel em `/admin`), Laravel em PHP 8.4, MariaDB 11.8.9.
- Branch publicada: **`producao`**, avançada só pelo Zocca (PR `main → producao` no GitHub). A `main` nunca vai
  ao ar sozinha.
- **Antes da virada para produção (fase 3) a M-51 precisa estar na `producao`**: ela tira a simulação de PIX do
  código de produção.

**Como ler este roteiro.** Cada passo diz o resultado **esperado** e, nos críticos (DNS, SSL, migrations, link do
`public_html`, cron, webhook e virada), **se der errado, faça X**. Cada fase termina com **Voltar atrás**: como
desfazer o que a fase fez. Se um passo falhar e o "se der errado" não resolver, pare ali e mande na thread a saída
do comando (sem senhas nem tokens).

Nos comandos, `<usuário>` é o seu usuário da Hostinger (o que aparece em `/home/<usuário>` no SSH) e
`PHP=/opt/alt/php84/usr/bin/php` (conferido no M-45). Na Hostinger o comando `composer` é a **versão 1**: use
sempre `composer2`, rodado com o PHP 8.4: `$PHP $(which composer2) ...`.

O PHP da Hostinger desliga `proc_open`, `exec` e `symlink` (entre outras; M-62). Por isso: o composer roda com
`--no-scripts` e os dois comandos que os scripts chamariam vão à mão (`package:discover` e `filament:upgrade`);
o link das fotos é criado com `ln -s` (o `artisan storage:link` falha); e os agendamentos rodam dentro do próprio
`schedule:run` (um `Schedule::command` não rodaria lá, e o `schedule:run` ainda imprimiria `DONE`).

Estrutura no servidor:

```
~/site-mimo/                               clone do repositório (branch producao)
~/site-mimo/backend/.env                   .env de produção (chmod 600; nunca no Git)
~/domains/api.mimoolab.com.br/public_html  -> link para ~/site-mimo/backend/public
~/domains/mimoolab.com.br/public_html      loja (o Web App publica aqui)
```

Backup: só o diário da própria Hostinger (hPanel), decisão do Zocca em 2026-11-24 (fase 4, "Backup").

---

## Fase 0 — Contas e DNS (antes de tudo)

1. **DNS na Hostinger.** O `mimoolab.com.br` usa os servidores DNS da Hostinger (`cosmos.dns-parking.com` e
   `nova.dns-parking.com`), não os do Registro.br: **todo registro deste roteiro é criado no hPanel** (Domínios →
   `mimoolab.com.br` → **DNS / Nameservers**, ou Sites → o site → DNS). O Registro.br só guarda a indicação dos
   servidores DNS; não crie registros lá (a zona do Registro.br não é consultada). Há **duas zonas** no hPanel:
   - **`api.mimoolab.com.br`** (a do site do backend). O `@` desta zona é o próprio `api.mimoolab.com.br`.
   - **`mimoolab.com.br`** (raiz, `www`, Resend). Hoje ela existe por causa de um **site PHP/HTML vazio e
     provisório**, criado só para a zona existir até a loja ser publicada. Não apague esse site antes da virada
     da loja para o Web App (1.1 item 2 e fase 3 item 4: exportar a zona antes).
   - Antes de mexer em qualquer zona: hPanel → DNS → **Exportar** (baixa a zona num arquivo). É o "voltar atrás":
     guarde o arquivo no gerenciador de senhas ou no PC.
   - **API:** na zona `api.mimoolab.com.br`, o `@` tem de ser um registro **A** com o IP do servidor (Sites →
     `api.mimoolab.com.br` → Detalhes / Painel do site → "Endereço IP"). **Não** pode ser `ALIAS` ou `CNAME` para
     `*.cdn.hstgr.net`: isso é a CDN da Hostinger ligada, e ela precisa ficar desligada na API (1.1 item 5).
   - **Loja** (`mimoolab.com.br` e `www`): só quando o Web App da loja for ligado ao domínio (fase 2, opção 1, ou
     fase 3, item 4). Com os servidores DNS da Hostinger, o hPanel cria ou troca esses registros sozinho ao ligar o
     domínio; confira depois na zona que a raiz `@` e o `www` apontam para o que o Web App indicou. Não reutilize o
     IP da API sem conferir: o Web App pode estar em outro servidor.
   - Um só registro A por nome. Se a zona tiver outro A, ou um **AAAA** (IPv6) apontando para outro lugar, no `@` da
     API, na raiz ou em `www`, apague-o: senão parte dos acessos (e a validação do SSL) cai no endereço errado. Se
     houver registro **CAA**, apague-o também (a Hostinger pede isso para o SSL gratuito).
   - Esperado: `nslookup api.mimoolab.com.br` no PowerShell mostra o IP do servidor (do hPanel), não um endereço da
     CDN; `nslookup -type=ns mimoolab.com.br` mostra `cosmos.dns-parking.com` e `nova.dns-parking.com`.
   - Se der errado: aparece outro IP ou "não encontrado" → confira no hPanel, na zona `api.mimoolab.com.br`, o
     nome (`@`), o tipo (A, não ALIAS/CNAME) e o IP, e se a alteração foi salva (propagação: minutos, até 24 h).
     Servidores DNS diferentes dos dois acima → alguém trocou no Registro.br: pare e avise o Zocca.
2. **Resend** (conta contato.mimoolab@gmail.com): domínio `mimoolab.com.br` **Verified** (informado pelo Zocca em
   2026-11-12), região **São Paulo (`sa-east-1`)**, rastreamento de abertura e de clique **desligados**, recebimento
   (inbound) **desligado**. Registros na zona **`mimoolab.com.br`** do hPanel (o hPanel completa o nome com
   `.mimoolab.com.br`):

   | Tipo | Nome | Valor |
   |---|---|---|
   | TXT | `resend._domainkey` | a chave DKIM `p=...` que o Resend mostra |
   | CNAME | `send` | `send.forge.rmta.net` |
   | CNAME | `rsend` | `rsend-sae1.forge.rmta.net` |
   | TXT | `_dmarc` | `v=DMARC1; p=none;` |

   A API key (permissão **Sending access**; é a senha do SMTP) está no Bitwarden e vai para o `.env` de produção
   (`MAIL_PASSWORD`, 1.4) pela mão do Zocca.
   - **Não há MX na raiz**: `pedidos@mimoolab.com.br` (remetente) **não recebe** respostas. Por isso todo e-mail
     da loja sai com Reply-To (`MAIL_REPLY_TO_ADDRESS`, 1.4) para um endereço que tenha caixa de entrada:
     **contato.mimoolab@gmail.com** (decisão do Zocca em 2026-11-11, M-58).
   - Esperado: `nslookup -type=txt resend._domainkey.mimoolab.com.br` mostra o valor `p=...` do Resend,
     `nslookup -type=cname send.mimoolab.com.br` mostra `send.forge.rmta.net` e o domínio segue "Verified".
   - Se der errado: "Failed"/"Pending" → compare no hPanel o nome (o erro comum é
     `resend._domainkey.mimoolab.com.br.mimoolab.com.br`, com o domínio repetido) e o valor inteiro (sem aspas a
     mais nem espaço no fim); depois clique em "Verify" de novo no Resend.
3. **Mercado Pago** (conta da loja): em Suas integrações → sua aplicação, anote as credenciais de **teste** e as
   de **produção** (Public Key e Access Token). Webhooks: URL `https://api.mimoolab.com.br/api/webhooks/mercadopago`,
   evento **Pagamentos**, no modo teste e no modo produção; anote a **assinatura secreta** de cada um.
   - **Chave PIX cadastrada** na conta Mercado Pago dona das credenciais (app do Mercado Pago → Pix → Minhas
     chaves). Sem ela o Mercado Pago não gera o QR Code, **nem com as credenciais de teste**: responde o erro
     `13253` "Collector user without key enabled for QR render" e a loja mostra que o PIX falhou (achado no ensaio
     de 2026-11-20).
   - **Public Key e Access Token do mesmo par**: copie os dois da **mesma tela** de credenciais (a de teste ou a de
     produção da mesma aplicação), e se renovar um, renove e copie os dois. Com chaves de pares diferentes o cartão
     falha com o erro `2006` "Card Token not found" (o token do cartão é criado com a Public Key da loja e o
     pagamento é feito com o Access Token da API; achado no ensaio de 2026-11-24).
4. **Melhor Envio** (conta da loja): token do **sandbox** (ensaio) e de **produção** (virada).
5. **Dados da loja:** razão social, CNPJ, cidade/UF (`.env` e `src/config/loja.js`). Sem eles o
   `mimoo:check-production` reprova (M-41).
6. **Gerenciador de senhas** (ex.: Bitwarden): guarde ali o `.env` inteiro, a senha do banco, a do admin, a API
   key do Resend. Nada disso vai para o Git, para o chat ou para o Drive.

**Voltar atrás (fase 0):** no hPanel → DNS → **Importar** o arquivo exportado no item 1 (ou recrie os registros à
mão a partir dele; propaga em até 24 h). No Resend, apague o domínio; na zona `mimoolab.com.br` do hPanel, os
registros `resend._domainkey`, `send`, `rsend` e `_dmarc`. As contas do Mercado Pago e do Melhor Envio podem ficar:
sem as credenciais no `.env`, nada é cobrado.

## Fase 1 — Infraestrutura

### 1.1 Sites, PHP e SSL

1. hPanel → Sites → Adicionar site → **`api.mimoolab.com.br`** como site próprio (subdomínio). Em Avançado →
   Configuração do PHP, escolha **8.4**.
2. Loja: hPanel → Sites → Criar site → **Web App** → Importar repositório Git → autorize o GitHub e escolha
   `DaniloZocca/site-mimo`, branch **`producao`**, Node **22**, comando `npm run build`, saída `dist`.
   Variáveis de build:
   ```
   VITE_API_URL=https://api.mimoolab.com.br
   VITE_MERCADOPAGO_PUBLIC_KEY=<Public Key de TESTE>
   ```
   Para onde apontar o domínio no ensaio, veja a fase 2 ("Loja fechada"). Se o ensaio for pelo domínio
   temporário (opção 2), crie o Web App sem ligar `mimoolab.com.br` e deixe o site provisório onde está.
   **Antes de ligar `mimoolab.com.br` ao Web App** (opção 1 ou fase 3, item 4) a Hostinger pede para remover o
   site PHP/HTML provisório que hoje segura a zona `mimoolab.com.br` (fase 0, item 1). Nessa hora:
   1. hPanel → DNS da zona `mimoolab.com.br` → **Exportar** e guarde o arquivo (tem os 4 registros do Resend);
   2. remova o site provisório e ligue `mimoolab.com.br` ao Web App (o hPanel ajusta a raiz `@` e o `www`);
   3. abra a zona `mimoolab.com.br` de novo e confira que `resend._domainkey`, `send`, `rsend` e `_dmarc` continuam
      lá com os mesmos valores (tabela da fase 0, item 2) e que o Resend segue "Verified".
   - Se der errado: a zona sumiu ou perdeu registros → hPanel → DNS → **Importar** o arquivo do passo 1 (ou recrie
     só os que faltam a partir dele) e clique em "Verify" no Resend. Até isso, os e-mails da loja podem falhar ou
     cair no spam.
3. Segurança → SSL: o certificado gratuito sai sozinho depois que o DNS do hPanel propaga, para os dois sites.
   Ligue **Forçar HTTPS** nos dois. A loja só ganha
   certificado quando `mimoolab.com.br` e `www` estiverem apontados para ela.
   - Esperado: `https://api.mimoolab.com.br` e `https://mimoolab.com.br` abrem com cadeado, sem aviso.
   - Se der errado: o SSL fica "pendente" mais de 1 h depois de o DNS propagar → Segurança → SSL → **Reinstalar**
     no site; confira que `nslookup api.mimoolab.com.br` aponta para o IP do servidor e que a zona do hPanel não
     tem outro A, um AAAA para outro lugar nem um CAA nesse nome (fase 0, item 1). Aviso de certificado em
     `www` → confira que `www` está na zona `mimoolab.com.br` do hPanel apontando para o Web App e instale o SSL
     também para `www.mimoolab.com.br` (o hPanel lista os dois).
4. **`www` → sem `www` pelo hPanel.** Não dá para confirmar que o Web App respeita um `.htaccess` dentro do build,
   então a loja não tem `.htaccess` (M-53): o redirecionamento é feito no hPanel. Domínios → `mimoolab.com.br` →
   **Redirecionamentos** (ou "Redirecionar domínio") → de `www.mimoolab.com.br` para `https://mimoolab.com.br`,
   tipo **301 (permanente)**, guardando o caminho se a opção existir. A API aceita (CORS) só a origem exata da loja,
   então a loja não pode funcionar em `www`.
   - Esperado: `curl.exe -sI https://www.mimoolab.com.br/` → `301` e `location: https://mimoolab.com.br/`.
   - O `www` precisa estar na zona `mimoolab.com.br` do hPanel apontando para a Hostinger (fase 0, item 1), senão o redirecionamento
     do hPanel nunca é alcançado.
   - Se der errado: `200` em `www` → o redirecionamento não foi salvo, ou o `www` está apontado como "alias" do
     Web App (remova o alias e crie o redirecionamento). Sem a opção no hPanel → peça ao suporte da Hostinger o
     redirecionamento 301 de `www` para o domínio sem `www`.
5. **CDN desligada na API.** Com os servidores DNS da Hostinger a CDN pode ser ligada, e ela já esteve ligada no
   `api.` (o `@` da zona virou `ALIAS` para `*.cdn.hstgr.net`). Ela precisa ficar **desligada** no `api.`:
   - Sites → `api.mimoolab.com.br` → Desempenho → **CDN** → desativada (se aparecer ativa, desative).
   - **Checagem do DNS:** hPanel → DNS da zona `api.mimoolab.com.br` → o `@` é um registro **A** com o IP do
     servidor (Sites → Detalhes → "Endereço IP"). Se ainda for `ALIAS`/`CNAME` para `*.cdn.hstgr.net` depois de
     desligar a CDN, apague-o e crie o A com o IP. Esperado: `nslookup api.mimoolab.com.br` mostra o IP do servidor.
   - Desligue também qualquer cache do servidor (Cache Manager/LiteSpeed) no `api.`.
   - A prova de que nada está na frente da API é o teste do IP real e dos cabeçalhos no 1.9 (sem `server: hcdn`).
   - Na loja a CDN é opcional (site estático, não mexe nos limites da API); este roteiro não depende dela.
   Motivo: a API não confia em proxy; atrás da CDN todos os clientes teriam o IP da CDN e os limites por IP
   (checkout, rastreio, login) valeriam para a loja inteira; e o filtro da CDN pode barrar o webhook.
   O webhook do Mercado Pago também tem limite por IP (M-100: 120 por minuto, `routes/api.php`), que supõe ver
   o IP real do Mercado Pago. **Se um dia a CDN for ligada no `api.`, esse limite precisa ser revisto antes**:
   todos os avisos chegariam com o IP da CDN e dividiriam o mesmo limite.

### 1.2 Banco

hPanel → Bancos de dados → Gerenciamento → novo banco e novo usuário com senha forte (gerada pelo gerenciador).
Anote nome do banco, usuário e senha.

**Consultas no banco (pelo SSH).** No ensaio, o banco `u294647749_mimoolab` não apareceu em Bancos de dados de
nenhum site do hPanel (nem o botão do phpMyAdmin). As consultas deste roteiro rodam então pelo SSH (1.3), com o
usuário e o banco do `.env`:

```bash
mysql -u u294647749_mimoo -p u294647749_mimoolab -e "SELECT order_number, shipping_price_source FROM orders ORDER BY created_at DESC LIMIT 5;"
```

Quando aparecer `Enter password:`, cole a senha do banco (gerenciador de senhas, a mesma do `DB_PASSWORD`): nada
aparece na tela enquanto você cola; depois aperte Enter. Nunca ponha a senha na própria linha (`-p<senha>`): ela
ficaria no histórico do shell. Use só consultas `SELECT`. Se o phpMyAdmin aparecer no hPanel, a aba **SQL** dele
serve do mesmo jeito.

### 1.3 SSH, ferramentas e código

```bash
ssh -p 65002 <usuário>@<IP do hPanel>
PHP=/opt/alt/php84/usr/bin/php
$PHP -v                          # PHP 8.4.27 ou mais novo
composer2 --version              # Composer version 2.x  (o "composer" é o 1.x: não use)
git --version
```

Chave de leitura do repositório (deploy key):

```bash
ssh-keygen -t ed25519 -C "hostinger-mimoo" -f ~/.ssh/id_ed25519 -N ""
cat ~/.ssh/id_ed25519.pub
```

No GitHub: repositório → Settings → Deploy keys → Add deploy key, cole a linha, **sem** marcar "Allow write access".

```bash
git clone -b producao git@github.com:DaniloZocca/site-mimo.git ~/site-mimo
```

### 1.4 `.env` de produção

```bash
cd ~/site-mimo/backend
cp .env.example .env
chmod 600 .env
nano .env
```

Abra o `.env` e deixe **cada chave** como abaixo. O modelo tem todas as chaves do `backend/.env.example` (o teste
`EnvModelDocTest` reprova o PR que acrescentar uma chave lá sem trazê-la para cá) e as que só a produção usa. Nenhum
valor aqui é segredo: onde há `<...>`, o comentário da linha diz de onde vem o valor. Segredos vêm do gerenciador
de senhas e só existem no `.env` do servidor. Deixe cada segredo **entre aspas simples**, como no modelo (`'...'`):
sem elas, um espaço ou um `#` na senha corta o valor ou quebra a leitura do arquivo. Se o gerenciador gerar uma
senha com aspas simples (`'`), gere outra.

<!-- modelo-env:inicio -->
```dotenv
# --- Aplicação ---
APP_NAME="MIMOO LAB"                          # fixo
APP_ENV=staging                               # fase 2 (ensaio) = staging; fase 3 (virada) = production
APP_KEY=                                      # deixe vazio: o "artisan key:generate" do 1.5 preenche; depois copie para o gerenciador
APP_DEBUG=false                               # fixo: true mostraria código e configuração ao visitante
APP_TIMEZONE=UTC                              # fixo (o banco e os logs usam UTC)
APP_URL=https://api.mimoolab.com.br           # fixo: endereço da API
FRONTEND_URL=https://mimoolab.com.br          # endereço da loja; no ensaio pelo domínio temporário: o endereço temporário (https://)
APP_LOCALE=pt_BR                              # fixo
APP_FALLBACK_LOCALE=pt_BR                     # fixo
APP_FAKER_LOCALE=pt_BR                        # fixo (só afeta dados de teste)
APP_MAINTENANCE_DRIVER=file                   # fixo: o "artisan down" do deploy.sh grava em storage/framework
APP_MAINTENANCE_STORE=database                # fixo (só vale com o driver cache)
BCRYPT_ROUNDS=12                              # fixo

# --- Logs ---
LOG_CHANNEL=stack                             # fixo
LOG_STACK=daily                               # fixo: um arquivo por dia
LOG_DAILY_DAYS=14                             # fixo: guarda 14 dias de log
LOG_DEPRECATIONS_CHANNEL=null                 # fixo
LOG_LEVEL=info                                # fixo

# --- Banco (hPanel → Bancos de dados, passo 1.2) ---
DB_CONNECTION=mariadb                         # fixo
DB_HOST=localhost                             # fixo na Hostinger
DB_PORT=3306                                  # fixo
DB_DATABASE=<nome do banco>                   # hPanel → Bancos de dados (ex.: u123456789_mimoo)
DB_USERNAME=<usuário do banco>                # hPanel → Bancos de dados
DB_PASSWORD='<senha do banco>'                # SEGREDO: gerenciador de senhas (criada no 1.2)

# --- Sessão, cookies e CORS ---
SESSION_DRIVER=database                       # fixo
SESSION_LIFETIME=120                          # fixo (minutos)
SESSION_ENCRYPT=false                         # fixo
SESSION_PATH=/                                # fixo
SESSION_DOMAIN=.mimoolab.com.br               # fixo: loja e API dividem o cookie do login de cliente
SESSION_SECURE_COOKIE=true                    # fixo: cookie só por HTTPS
SESSION_SAME_SITE=lax                         # fixo
CORS_ALLOWED_ORIGINS=https://mimoolab.com.br  # endereço da loja; no ensaio pelo domínio temporário: o endereço temporário (https://)

# --- Infraestrutura (sem Redis, Memcached, S3 nem broadcast na Hostinger) ---
BROADCAST_CONNECTION=log                      # fixo (não usado)
FILESYSTEM_DISK=local                         # fixo: imagens em storage/app/public
QUEUE_CONNECTION=database                     # fixo: o cron do 1.7 processa a fila
CACHE_STORE=database                          # fixo
CACHE_PREFIX=                                 # fixo (vazio)
MEMCACHED_HOST=127.0.0.1                      # fixo (não usado)
REDIS_CLIENT=phpredis                         # fixo (não usado)
REDIS_HOST=127.0.0.1                          # fixo (não usado)
REDIS_PASSWORD=null                           # fixo (não usado)
REDIS_PORT=6379                               # fixo (não usado)
AWS_ACCESS_KEY_ID=                            # vazio (não usado)
AWS_SECRET_ACCESS_KEY=                        # vazio (não usado)
AWS_DEFAULT_REGION=us-east-1                  # fixo (não usado)
AWS_BUCKET=                                   # vazio (não usado)
AWS_USE_PATH_STYLE_ENDPOINT=false             # fixo (não usado)

# --- E-mail (Resend, fase 0 item 2) ---
MAIL_MAILER=smtp                              # fixo
MAIL_HOST=smtp.resend.com                     # fixo
MAIL_PORT=465                                 # fixo
MAIL_ENCRYPTION=ssl                           # fixo
MAIL_USERNAME=resend                          # fixo (é a palavra "resend" mesmo)
MAIL_PASSWORD='<API key do Resend>'           # SEGREDO: Resend → API Keys (Sending access), guardada no gerenciador
MAIL_FROM_ADDRESS=pedidos@mimoolab.com.br     # fixo (domínio verificado no Resend)
MAIL_FROM_NAME="MIMOO LAB"                    # fixo
MAIL_REPLY_TO_ADDRESS=contato.mimoolab@gmail.com  # fixo (decisão do Zocca, M-58): as respostas dos clientes chegam aqui (o remetente pedidos@ não recebe, fase 0 item 2)
MAIL_REPLY_TO_NAME="MIMOO LAB"                # fixo

# --- Mercado Pago (fase 0 item 3) ---
MERCADOPAGO_ACCESS_TOKEN='<Access Token>'     # SEGREDO: Suas integrações → credenciais de TESTE (fase 2) / de PRODUÇÃO (fase 3)
MERCADOPAGO_PUBLIC_KEY=<Public Key>           # Suas integrações → a de TESTE (fase 2) / a de PRODUÇÃO (fase 3); a mesma da loja
MERCADOPAGO_WEBHOOK_SECRET='<assinatura>'     # SEGREDO: Webhooks → assinatura secreta do modo teste (fase 2) / produção (fase 3)
MERCADOPAGO_BASE_URL=https://api.mercadopago.com  # fixo
MIMOO_AUTO_CANCEL_ENABLED=false               # M-97: false até você conferir o --dry-run (ver "Cancelamento automático" na fase 4); depois true

# --- Melhor Envio (fase 0 item 4) ---
MELHOR_ENVIO_URL=https://sandbox.melhorenvio.com.br  # fase 2; fase 3: https://melhorenvio.com.br
MELHOR_ENVIO_TOKEN='<token>'                  # SEGREDO: Melhor Envio → token do sandbox (fase 2) / de produção (fase 3)
SHIPPING_ORIGIN_CEP=13400760                  # fixo: CEP de onde a loja despacha (Rua Tiradentes, Piracicaba/SP), só números

# --- Dados da loja (fase 0 item 5; Política de Privacidade e rodapé dos e-mails) ---
LOJA_RAZAO_SOCIAL="<razão social>"            # cartão CNPJ da loja
LOJA_CNPJ=<CNPJ>                              # cartão CNPJ da loja
LOJA_CIDADE_UF="<Cidade / UF>"                # cartão CNPJ da loja

# --- Admin do painel (só durante o 1.5) ---
ADMIN_EMAIL=<e-mail do admin do painel>       # o e-mail com que você vai entrar no /admin
ADMIN_PASSWORD='<senha forte>'                # SEGREDO: gerenciador; APAGUE esta linha logo depois do seeder (1.5)

# --- Vite (sobra do Laravel; a loja não usa este arquivo) ---
VITE_APP_NAME="${APP_NAME}"                   # fixo
```
<!-- modelo-env:fim -->

Sobre `SESSION_DOMAIN` e `CORS_ALLOWED_ORIGINS` no ensaio pelo domínio temporário: o login de cliente só
funciona com loja e API sob o mesmo domínio. No domínio temporário o cadastro/login dá 419 (o
`mimoo:check-production` avisa); teste a conta de cliente depois de ligar `mimoolab.com.br` (fase 3, item 4).

### 1.5 Instalação

```bash
cd ~/site-mimo/backend
PHP=/opt/alt/php84/usr/bin/php
(umask 022 && $PHP $(which composer2) install --no-dev --optimize-autoloader --no-interaction --no-scripts)
(umask 022 && $PHP artisan package:discover --ansi && $PHP artisan filament:upgrade)
$PHP artisan key:generate --force
$PHP artisan migrate --force
$PHP artisan db:seed --class=AdminUserSeeder --force     # antes do config:cache (o seeder lê o .env direto)
nano .env                                                 # apague a linha ADMIN_PASSWORD
ln -s ~/site-mimo/backend/storage/app/public ~/site-mimo/backend/public/storage   # no lugar do storage:link
$PHP artisan config:cache && $PHP artisan route:cache && $PHP artisan view:cache
$PHP artisan mimoo:check-production
```

- Esperado no composer: termina sem erro (com `--no-scripts` ele não chama o `artisan`). Sem o `--no-scripts` ele
  para em `The Process class relies on proc_open`: os pacotes ficam instalados e basta rodar a linha seguinte
  (`package:discover` e `filament:upgrade`).
- Esperado no `filament:upgrade`: `Successfully upgraded!`.
- Esperado no `ln -s`: `ls -la ~/site-mimo/backend/public/storage` mostra `-> /home/<usuário>/site-mimo/backend/storage/app/public`.
  O `mimoo:check-production` avisa se o link faltar ou apontar para outro lugar.
- Esperado no `migrate --force`: uma linha `DONE` por migration, sem erro.
- Se der errado no `migrate`: `Access denied` ou `Unknown database` → confira `DB_DATABASE`, `DB_USERNAME` e
  `DB_PASSWORD` no `.env` contra o hPanel (o usuário precisa estar ligado ao banco, com todos os privilégios). Erro
  no meio das migrations → `$PHP artisan migrate:status` mostra onde parou; como o banco ainda está vazio, corrija e
  rode `$PHP artisan migrate:fresh --force` (**só aqui**, na instalação: apaga tudo). Mande a saída na thread.
- **Nunca** rode `db:seed` sem `--class`: o seeder completo cria produtos de demonstração.
- Copie a `APP_KEY` que o `key:generate` gravou no `.env` para o gerenciador de senhas.
- No ensaio o `mimoo:check-production` reprova o `APP_ENV`, o token de teste do Mercado Pago e o Melhor Envio do
  sandbox: é o esperado nesta fase. Qualquer outro item da lista precisa ser corrigido.

### 1.6 Publicar a API (link do `public_html`)

```bash
ls -la ~/domains/api.mimoolab.com.br/public_html      # só o default.php da Hostinger (ou vazio)
rm -r ~/domains/api.mimoolab.com.br/public_html
ln -s ~/site-mimo/backend/public ~/domains/api.mimoolab.com.br/public_html
```

- Esperado: `ls -la ~/domains/api.mimoolab.com.br/` mostra `public_html -> /home/<usuário>/site-mimo/backend/public`
  e `https://api.mimoolab.com.br/up` responde 200.
- Se der errado: `403`/`404` → confira o link com `ls -la` (o destino precisa existir); recrie com
  `rm ~/domains/api.mimoolab.com.br/public_html` (apaga só o link) e o `ln -s` de novo. Página padrão da Hostinger
  → o `rm -r` não rodou e a pasta antiga continua lá. `500` → `tail -50 ~/site-mimo/backend/storage/logs/laravel-*.log`
  e mande o `error_ref` na thread.
- Voltar atrás: `rm ~/domains/api.mimoolab.com.br/public_html && mkdir ~/domains/api.mimoolab.com.br/public_html`.

### 1.7 Cron (fila de e-mails)

hPanel → Avançado → Cron Jobs → **Personalizado**, a cada minuto (`* * * * *`):

```
/opt/alt/php84/usr/bin/php /home/<usuário>/site-mimo/backend/artisan schedule:run >> /dev/null 2>&1
```

- Esperado: `$PHP artisan schedule:list` mostra `limpeza-failed-jobs` (todo dia) e `fila` (todo minuto). Os dois
  rodam dentro do próprio `schedule:run`, sem processo filho (o PHP da Hostinger não tem `proc_open`; M-62).
- Esperado, depois de 2 minutos: o `mimoo:check-production` não reclama de job parado e
  `grep -c "Erro não tratado" ~/site-mimo/backend/storage/logs/laravel-$(date +%F).log` não aumenta de um minuto
  para o outro.
- Se der errado: job parado ou e-mail que não sai → rode a mesma linha do cron à mão no SSH (sem o `>> /dev/null`)
  e veja o erro; confira o caminho absoluto `/home/<usuário>/...` (o cron não entende `~`) e o PHP
  `/opt/alt/php84/usr/bin/php`. O hPanel mostra a saída do cron em Cron Jobs → "Ver saída", se existir.
- Voltar atrás: apague o cron no hPanel; os e-mails ficam na fila (tabela `jobs`) e saem quando ele voltar.

### 1.8 OPcache e `expose_php`

- OPcache: fica ligado. Confira que ele relê os arquivos alterados (senão o deploy não "pega"):
  ```bash
  echo '<?php echo "validate_timestamps=", ini_get("opcache.validate_timestamps"), " revalidate_freq=", ini_get("opcache.revalidate_freq");' > ~/site-mimo/backend/public/opcache-check.php
  ```
  Abra `https://api.mimoolab.com.br/opcache-check.php`: precisa mostrar `validate_timestamps=1`. **Apague em
  seguida:** `rm ~/site-mimo/backend/public/opcache-check.php`. Se mostrar `0`, me avise: o `deploy.sh` vai precisar
  reiniciar o PHP pelo hPanel a cada deploy.
- `expose_php`: em Avançado → Configuração do PHP → Opções do PHP, desligue `expose_php` se a opção existir. Se
  não existir, o `backend/public/.htaccess` já remove o cabeçalho `X-Powered-By` (conferido no 1.9).

### 1.9 Testes de infraestrutura (PowerShell do seu PC)

| Teste | Comando | Esperado |
|---|---|---|
| API no ar | `curl.exe -sI https://api.mimoolab.com.br/up` | `HTTP/1.1 200` (ou `HTTP/2 200`), `strict-transport-security`, **sem** `x-powered-by`, **sem** `server: hcdn`, **sem** `x-hcdn-*` e **sem** `x-litespeed-cache` |
| Arquivos com ponto | `curl.exe -s -o NUL -w "%{http_code}" https://api.mimoolab.com.br/.user.ini` e o mesmo com `/.env`, `/.htaccess` e `/.git/config` | `403` ou `404` nos quatro (se algum der `200`, tire a API do ar com `$PHP artisan down` e mande na thread) |
| CORS da loja | `curl.exe -sI -H "Origin: https://mimoolab.com.br" https://api.mimoolab.com.br/api/products` | `access-control-allow-origin: https://mimoolab.com.br` |
| CORS de outro site | o mesmo com `-H "Origin: https://exemplo.com"` | `access-control-allow-origin: https://mimoolab.com.br` (a origem da loja, **não** `*` nem `https://exemplo.com`). Com uma origem só no `CORS_ALLOWED_ORIGINS`, a API sempre devolve essa origem, seja qual for o site que perguntou, e o navegador do outro site recusa a resposta porque o endereço não é o dele. No ensaio pelo domínio temporário, aparece o endereço temporário nos dois testes. Errado é aparecer `*` ou `https://exemplo.com` |
| Painel | abrir `https://api.mimoolab.com.br/admin` | tela de login; o admin entra |
| Imagens | cadastrar um produto com foto no painel (escolher a foto, recortar no editor de imagem e salvar) e abrir a foto | abre em `https://api.mimoolab.com.br/storage/products/...` |
| Só fotos em `/storage` (M-80) | no SSH: `echo '<?php echo "M80-EXECUTOU";' > ~/site-mimo/backend/storage/app/public/m80-teste.php`; no PowerShell: `curl.exe -s -o NUL -w "%{http_code}" https://api.mimoolab.com.br/storage/m80-teste.php`; no SSH, **logo em seguida**: `rm ~/site-mimo/backend/storage/app/public/m80-teste.php` | `403`. Se der `200`, apague o arquivo na hora, tire a API do ar com `$PHP artisan down` e mande na thread (o servidor executa PHP em `/storage`) |
| `nosniff` nos arquivos (M-80) | `curl.exe -sI https://api.mimoolab.com.br/storage/products/<nome de uma foto>` e `curl.exe -sI https://api.mimoolab.com.br/api/products` | os dois com **uma** linha `x-content-type-options: nosniff`; na foto, `content-type: image/...`. O painel abre com o visual de sempre |
| `www` | `curl.exe -sI https://www.mimoolab.com.br/` | `301` para `https://mimoolab.com.br/` |

**IP real** (prova de que a CDN não está na frente):

```bash
echo '<?php header("Content-Type: text/plain"); echo $_SERVER["REMOTE_ADDR"];' > ~/site-mimo/backend/public/ip-check.php
```

Abra `https://api.mimoolab.com.br/ip-check.php` e compare com o seu IP (pesquise "qual é meu ip"). Precisam ser
iguais. **Apague em seguida:** `rm ~/site-mimo/backend/public/ip-check.php` (o `deploy.sh` recusa rodar com esse
arquivo lá). Se for diferente, a CDN (ou um proxy) está na frente da API: não siga para a fase 2.

**Voltar atrás (fase 1):** nada está aberto ao público ainda. Para recomeçar do zero: apague o cron (1.7), desfaça
o link (1.6), apague o banco e o usuário no hPanel (1.2), `rm -rf ~/site-mimo` no SSH, remova a deploy key no
GitHub (Settings → Deploy keys) e apague os dois sites no hPanel. O `.env` guardado no gerenciador de senhas
permite refazer o 1.4 sem gerar segredos novos (a `APP_KEY` tem de ser a mesma se o banco for mantido).

## Fase 2 — Ensaio com credenciais de teste (loja fechada)

`.env` como na fase 1 (`APP_ENV=staging`, credenciais de **teste**). Em `production` um pagamento de teste vai
para "Pagamento em revisão" (a API só libera pagamento real em produção); por isso o ensaio é em `staging`.

### Loja fechada: duas opções

- **Opção 1 — senha na loja.** Se o site da loja tiver Avançado → **Proteger pasta com senha** (ou "Password
  Protect Directories"), proteja o `public_html` da loja. `mimoolab.com.br` já pode apontar para a loja (registros da raiz e do `www`
  na zona `mimoolab.com.br` do hPanel, fase 0 item 1; antes, exporte a zona e confira o Resend como no 1.1 item 2).
- **Opção 2 — domínio temporário.** Se o Web App não tiver essa opção, faça o ensaio no **domínio temporário** que
  o hPanel mostra para a loja (Sites → Detalhes) e só ligue `mimoolab.com.br` à loja na virada (fase 3). No
  ensaio, `FRONTEND_URL` e `CORS_ALLOWED_ORIGINS` recebem o endereço temporário (com `https://`) e a conta de
  cliente fica para depois da virada (item 6 abaixo).

Depois de mudar o `.env`: `$PHP artisan config:cache`.

### Checklist do ensaio

Para cada item: o que fazer → o que conferir. Com algum item falhando, não siga para a fase 3.

1. **Webhook teste B** — Mercado Pago → Webhooks (modo teste) → Simular notificação, evento `payment`, na URL da API
   → a resposta mostrada é **422** "Falha na verificação reversa do pagamento" (a assinatura passou e a API foi
   consultar um pagamento inventado). Se der errado: `401` = assinatura secreta errada no `.env` (confira que é a
   do modo **teste** e rode `$PHP artisan config:cache`); `403` sem corpo do Laravel = bloqueio da Hostinger ou
   CDN ligada no `api.` (refaça o 1.1 item 5 e mande na thread o que apareceu); `503` = API em manutenção
   (`$PHP artisan up`); `500` = mande o `error_ref` do log.
2. **PIX** com um comprador de teste → pedido aprovado vira "Na fila" no painel e o e-mail
   "pedido confirmado" chega em até ~1 min, com Reply-To para o endereço definido no `MAIL_REPLY_TO_ADDRESS` (fase 0, item 2). Responda esse e-mail e
   confira que a resposta chega na caixa desse endereço.
   - E-mail do comprador: use um **e-mail real de outra pessoa** (não o da conta Mercado Pago). Com as credenciais de
     teste da conta real, o e-mail de um usuário de teste (`test_user...@testuser.com`) é recusado com o erro
     `4390` "Payer email forbidden", e o da própria conta também (não dá para comprar de si mesmo).
   - Erro `13253` = a conta não tem chave PIX (fase 0, item 3).
3. **Cartão de teste aprovado** (resposta na hora) e um **recusado** (mensagem de erro na loja, pedido pendente).
   Erro `2006` "Card Token not found" = Public Key da loja e Access Token da API de pares diferentes (fase 0,
   item 3): confira as duas na mesma tela de credenciais, troque a que estiver errada (na loja, com Redeploy; na
   API, com `$PHP artisan config:cache`).
4. **Painel**: iniciar impressão → acabamento → expedir com código de rastreio → entregue. Chegam os e-mails de
   impressão e de envio.
5. **Rastreio** na loja pelo número do pedido + CPF, e pelo botão "Acompanhar" do e-mail (abre a loja).
6. **Conta de cliente** (só com loja e API em `mimoolab.com.br`): cadastro, e-mail de confirmação, link abre a
   loja e confirma, "Meus pedidos", "Esqueci minha senha"; cadastrar de novo o mesmo e-mail mostra a mesma
   mensagem e chega o aviso "Alguém tentou criar uma conta com seu e-mail" (M-44).
7. **Frete**: pelo SSH (consulta do 1.2), `SELECT order_number, shipping_price_source FROM orders ORDER BY created_at DESC LIMIT 1;`
   mostra `melhor_envio` (não `fallback`).
8. **Log sem dados pessoais**: `grep -c "@" ~/site-mimo/backend/storage/logs/laravel-*.log` não deve achar
   e-mail de cliente (só o que você mesmo digitou em teste, se algum); erro inesperado aparece com `error_ref`.
9. **Backup**: confira o backup da Hostinger como na fase 4 ("Backup"): na aba **Restaurar e baixar** aparece o
   banco `u294647749_mimoolab`, com um backup do dia ou do anterior (no ensaio: diário, o último em 24/11 às 03:34).
   **Não clique em restaurar.**
10. **Monitoramento**: monitores como na fase 4 ("Monitoramento"), o da API em `/api/products`. `$PHP artisan down`
    → em até ~10 min o monitor da API fica **Down** e o alerta chega nos dois e-mails → `$PHP artisan up` → chega
    o aviso de volta. (O `/up` não serve para este teste: ele responde 200 mesmo em manutenção.)
11. **Atualização**: avance a `producao` com qualquer mudança pequena e rode o `deploy.sh` (seção "Atualizar").
    Em `staging` o `mimoo:check-production` reprova de propósito (APP_ENV e credenciais de teste), então o deploy
    termina com "ERRO no passo: mimoo:check-production" e a API **fica em manutenção**: é o comportamento certo.
    Confira que só esses itens aparecem e tire da manutenção à mão: `$PHP artisan up`. Na produção isso não
    acontece: o check passa e o script sai da manutenção sozinho.

No fim do ensaio, limpe os dados de teste (ainda não há nada real):

```bash
$PHP artisan migrate:fresh --force
$PHP artisan config:clear
nano .env                                   # recoloque ADMIN_PASSWORD
$PHP artisan db:seed --class=AdminUserSeeder --force
nano .env                                   # apague ADMIN_PASSWORD de novo
$PHP artisan config:cache
```

e recadastre o catálogo pelo painel. As imagens de teste em `storage/app/public/products` podem ser apagadas.

**Voltar atrás (fase 2):** a loja segue fechada (senha ou domínio temporário) e só há dados de teste. Se o ensaio
reprovar num item, corrija e repita o item; para descartar tudo, use a limpeza acima. Os backups da Hostinger com
dados de teste saem sozinhos com o tempo (não precisa apagar).

## Fase 3 — Virar produção

Pré-requisito: **M-51 na `producao`** (sem simulação de PIX no código de produção).

Pré-requisito: **data da publicação das páginas legais na `producao`** (M-63): um PR preenche `atualizadoEm` em
`src/config/loja.js` com a data da virada (hoje a Política e os Termos mostram "[a preencher: data da publicação]").
Sem ele, não publique a loja no item 2.

1. **`.env` da API** com as credenciais de **produção**:
   `APP_ENV=production`, `MERCADOPAGO_ACCESS_TOKEN`/`MERCADOPAGO_PUBLIC_KEY` de produção,
   `MERCADOPAGO_WEBHOOK_SECRET` do webhook de **produção**, `MELHOR_ENVIO_URL=https://melhorenvio.com.br`,
   `MELHOR_ENVIO_TOKEN` de produção; `FRONTEND_URL` e `CORS_ALLOWED_ORIGINS` = `https://mimoolab.com.br`.
   Public Key e Access Token de produção copiados da **mesma tela** de credenciais (fase 0, item 3; senão o
   cartão falha com `2006`). **Confira de novo a chave PIX** depois da troca da conta do Mercado Pago do CPF para o
   CNPJ: a conta que vale é a dona das credenciais de produção, e sem chave PIX nela o PIX falha com `13253` (fase 0,
   item 3).
   Depois:
   ```bash
   $PHP artisan config:cache
   $PHP artisan mimoo:check-production
   ```
   Precisa terminar com **"Configuração de produção ok."** (cole a saída na thread).
   Se der errado: o check lista só os **nomes** das chaves com problema; corrija no `.env`, rode `config:cache` e o
   check de novo. Não siga para o item 2 com o check reprovado.
2. **Loja com a chave pública de PRODUÇÃO:** no Web App, troque a variável de build
   `VITE_MERCADOPAGO_PUBLIC_KEY` pela **Public Key de produção** e publique de novo (Redeploy). Chave de teste na
   loja com token de produção na API = cartão falhando. Confira na loja que o formulário de cartão abre e
   reconhece a bandeira de um cartão real (sem pagar).
   Se der errado: o formulário não abre ou dá "public key inválida" → a variável foi trocada mas não houve
   Redeploy, ou a chave é de outra aplicação; confira no Mercado Pago e publique de novo.
3. **Consultas só leitura** pelo SSH (1.2) ou no phpMyAdmin, depois de recadastrar o catálogo:
   `/mnt/project-files/consultas/produtos-sem-cor-ou-tamanho.sql` (produto sem cor/tamanho vinculado dá 422 no
   checkout, M-03) e `docs/consultas/m-29-pecas-sem-preco.sql` (peça/tamanho abaixo de R$ 0,01 dá 422, M-29).
   Esperado: nenhuma linha. Se aparecer alguma, corrija o produto no painel antes de abrir.
4. Se o ensaio foi no domínio temporário (opção 2): **exporte a zona `mimoolab.com.br`**, remova o site
   provisório, ligue `mimoolab.com.br` ao Web App da loja e confira os 4 registros do Resend (1.1 item 2: se
   sumirem, reimporte), confira a raiz e o `www` na zona do hPanel (fase 0, item 1), espere o SSL e
   repita os testes da conta de cliente (fase 2, item 6) e do `www` (1.9).
5. **Compra real pequena**: o produto mais barato, pago com PIX por você → "Na fila" no painel e e-mail de
   confirmação. Depois, **estorno** pelo painel do Mercado Pago e o pedido tratado como no
   `docs/runbook-liberar-pedido-em-revisao.md` / cancelamento manual (pedido pago não se cancela pelo painel).
   Uma compra com cartão real pequena prova o item 2.
   Se der errado: pedido fica "Aguardando pagamento" depois do PIX pago → o webhook de **produção** não chegou ou
   foi recusado: Mercado Pago → Webhooks (modo produção) → histórico de notificações mostra o código da resposta
   (401 = `MERCADOPAGO_WEBHOOK_SECRET` ainda é o de teste). Pedido em "Pagamento em revisão" → siga o
   `docs/runbook-liberar-pedido-em-revisao.md`. Não abra a loja até uma compra real chegar em "Na fila".
6. Tire a senha da loja (opção 1). **Loja aberta.**

**Voltar atrás (fase 3):** feche a loja de novo e pare a API sem perder nada:
1. `$PHP artisan down --retry=60` (a loja não consegue criar pedido; o Mercado Pago reenvia os webhooks depois).
2. Recoloque a senha da loja (opção 1) ou tire `mimoolab.com.br` do Web App (opção 2).
3. **Não** volte o `.env` para as credenciais de teste se já houver pedido real: os pagamentos reais precisam do
   token de produção para serem conferidos. Pedidos reais pagos são tratados um a um (estorno pelo Mercado Pago).
4. Corrija, rode `$PHP artisan mimoo:check-production` e `$PHP artisan up`.

## Fase 4 — Rotina

### Atualizar (cada deploy)

1. No GitHub, abra um PR `main → producao` e faça o merge (o Web App publica a loja sozinho nesse momento).
2. No SSH:
   ```bash
   bash ~/site-mimo/deploy/hostinger/deploy.sh
   ```
   O script recusa rodar se o clone não estiver na branch `producao` ou se houver arquivo alterado ou novo no
   repositório (`git status`), sem mexer em nada. Depois mostra a versão no ar e a que vai entrar, pede
   confirmação, põe a API em manutenção (o webhook recebe 503 e o Mercado Pago reenvia), atualiza o código só por
   avanço (fast-forward), roda `composer2 install --no-dev --no-scripts`, apaga os caches que o composer apagaria,
   roda `package:discover` e `filament:upgrade` (o PHP da Hostinger não tem `proc_open`; M-62), `migrate --force`, refaz os caches, roda o
   `mimoo:check-production`, reinicia o worker e **só então** sai da manutenção. Os arquivos que ele gera
   (caches com a configuração) ficam só para o seu usuário (`umask 077`).
   - Esperado: termina com `Deploy ok: <commit> <mensagem>`.
   - Se der errado: o script mostra `ERRO no passo: <passo>`, deixa a API **em manutenção** e imprime os comandos
     para voltar (rodar de novo depois de corrigir, ou voltar para a versão anterior). Ele nunca sai da
     manutenção sozinho depois de um erro, nem com o check reprovado.
3. Não edite arquivos do repositório no servidor e apague os arquivos de teste (`opcache-check.php`,
   `ip-check.php`) depois de usar: o script recusa rodar com o `git status` sujo.
4. **Só no deploy que trouxer a M-80:** depois do `Deploy ok`, apague a pasta antiga dos temporários, que não é
   mais usada nem limpa sozinha (`rm -r ~/site-mimo/backend/storage/app/public/livewire-tmp`), e faça as linhas
   "Imagens", "Só fotos em `/storage`" e "`nosniff` nos arquivos" do 1.9. O `.htaccess` provisório que você criou
   em `storage/app/public` é trocado pelo versionado no próprio deploy (o Git substitui o arquivo ignorado).
5. **Só no deploy que trouxer a M-86:** depois que o Web App publicar a loja, faça a conferência de
   "Cabeçalhos da loja (M-86)" logo abaixo.
6. **Só no deploy que trouxer a M-103 (tabelas `pos_*` do Mimoo PDV):** **antes** do passo 1, faça um backup do
   banco pelo hPanel (site `api.mimoolab.com.br` → **Arquivos** → **Backups**, como em "Backup" abaixo) e confira
   na aba **Restaurar e baixar** que o banco `u294647749_mimoolab` aparece com a data de hoje. As 4 migrations só
   criam tabelas `pos_*` novas e vazias, sem mexer em nenhuma tabela da loja; se precisar voltar, o
   `$PHP artisan migrate:rollback --step=4` é seguro enquanto nenhum celular tiver sincronizado (apaga só as `pos_*`).
   **Se o mesmo deploy trouxer a M-105 (sync do PDV):** são 5 migrations e o rollback seguro passa a ser
   `--step=5`. Depois do `Deploy ok`, gere o convite de cada celular com `$PHP artisan mimoo:pdv-convite` (o código
   vale 15 min e é de uso único; não cole o código em chat nem em ticket). Celular perdido:
   `$PHP artisan mimoo:pdv-revogar A` (a letra do aparelho).

### Cabeçalhos da loja (M-86)

A loja manda os cabeçalhos de segurança pelo `public/.htaccess` (o Vite copia para a raiz publicada). Só dá para
saber se o Web App da Hostinger respeita o arquivo no ar. Faça logo depois de a loja ser publicada, com a sacola
vazia e sem pagar nada de verdade.

1. **Cabeçalhos (computador, Chrome):** abra a loja, `F12` → aba **Rede** (Network) → recarregue → clique na
   primeira linha (o endereço da loja) → **Cabeçalhos de resposta**. Precisam aparecer os 6:
   `strict-transport-security: max-age=86400`, `x-frame-options: DENY`, `x-content-type-options: nosniff`,
   `referrer-policy: strict-origin-when-cross-origin`, `permissions-policy: camera=(), microphone=(), geolocation=()`
   e um `content-security-policy` que começa com `default-src 'self'` (o `upgrade-insecure-requests` da Hostinger
   pode aparecer numa linha à parte; é normal). Se não aparecerem: o Web App ignorou o arquivo; mande na thread
   (nada quebrou, a loja só segue sem a proteção).
2. **Console (computador):** deixe o `F12` aberto na aba **Console** durante os passos 3 a 5. Não pode aparecer
   nenhuma linha vermelha com `Content Security Policy` / `Refused to` (recusado).
3. **Loja (computador, iPhone/Safari e Android/Chrome):** vitrine, abrir um produto, pôr na sacola, calcular o
   frete pelo CEP (o endereço preenche sozinho pelo ViaCEP), entrar/cadastrar na Área do Cliente e rastrear um
   pedido. Ao pôr na sacola, o confete aparece. As fontes e as fotos aparecem como antes (as fotos vêm de `https://api.mimoolab.com.br`; se o
   `VITE_API_URL` do Web App ou o `APP_URL` da API forem outro endereço, a CSP bloqueia a API e as fotos).
4. **Cartão (computador e celulares):** vá até o pagamento com cartão: o formulário aparece. Envie um pagamento com
   um **cartão de teste** do Mercado Pago (Mastercard `5031 4332 1540 6351`, validade `11/30`, CVV `123`, titular
   `OTHE`) até a loja mostrar a resposta do servidor. Com as credenciais de produção o cartão de teste é **recusado**:
   isso é o esperado e prova que o formulário e o envio funcionam. Uma mensagem de erro do próprio formulário sobre
   o cartão também vale como resposta. O que reprova é o formulário não aparecer, o botão não fazer nada ou uma
   linha de bloqueio no console. Se um pedido for criado, cancele no painel, como o do PIX.
5. **PIX (computador e celulares):** vá até o QR Code (aparece a imagem e o "Copia e Cola"). Não pague; o pedido
   pendente fica para cancelar no painel.
6. **Se algo for bloqueado no ar** (passo 2 com linha de bloqueio, ou 3 a 5 sem funcionar): reverta o PR da M-86 no
   GitHub (botão **Revert** no PR → novo PR → merge na `main` → PR `main → producao`) e deixe o Web App publicar de
   novo; a loja volta a como era. Mande na thread o que falhou (print do console).

### Cancelamento automático de pedido não pago (M-97)

Pedido "Aguardando pagamento" com mais de 1 dia é cancelado sozinho (de hora em hora, até 20 por vez), mas só
depois de conferir no Mercado Pago: pagamento aprovado, PIX ainda no prazo, pagamento em andamento sem data de
vencimento (cartão em análise) ou consulta com erro **não** são cancelados (os três últimos viram aviso no log).
Pedido em "Pagamento em revisão" nunca é cancelado sozinho. O cliente recebe o e-mail de pedido cancelado.

Nasce **desligado**. Para ligar, uma vez, depois do deploy que trouxe o M-97:

1. No SSH: `cd ~/site-mimo/backend && $PHP artisan mimoo:cancelar-pedidos-nao-pagos --dry-run`.
   Mostra cada pedido que passou de 1 dia sem pagamento e o que aconteceria com ele. Nada é cancelado.
2. Confira a lista (no painel, pelo número do pedido). Se algum "seria cancelado" não deveria ser, **pare** e avise.
3. No `.env` do servidor: `MIMOO_AUTO_CANCEL_ENABLED=true`; depois `$PHP artisan config:cache`.
4. `$PHP artisan mimoo:check-production`: o aviso "MIMOO_AUTO_CANCEL_ENABLED desligado" some.

Para desligar: `MIMOO_AUTO_CANCEL_ENABLED=false` e `config:cache`.

### Voltar atrás (fase 4): voltar uma versão

```bash
bash ~/site-mimo/deploy/hostinger/deploy.sh <commit anterior>   # o deploy.sh mostra qual era
```

Só aceita um commit que já esteve na `producao`. Migration nova não é desfeita por isso: se a versão que falhou
trouxe migration, leia o PR dela antes de voltar. Se ele disser que o `migrate:rollback` é seguro, rode
`$PHP artisan migrate:rollback --step=<n.º de migrations novas>` **antes** de voltar o código; se não disser, volte
só o código e mande na thread. Na loja, o Web App tem o histórico de deploys para republicar o anterior (ou faça
um PR revertendo na `producao`).

### Backup (só o da Hostinger)

**Decisão do Zocca (2026-11-24):** o backup é só o **diário automático da Hostinger**. Não há cópia fora da
Hostinger (rclone + Google Drive): o risco de perder os backups junto com a conta ou o servidor foi aceito. Por
isso o roteiro não tem mais script nem cron de backup (o `deploy/hostinger/backup.sh` saiu do repositório na M-73).
O `rclone` que tenha sobrado em `~/bin/rclone` não atrapalha; para tirar: `rm ~/bin/rclone`.

**Conferir (uma vez por mês e depois de cada deploy com migration):**

1. hPanel → no seletor **Nome do site**, escolha **`api.mimoolab.com.br`** (o banco fica no backup desse site, não
   no da loja) → **Arquivos** → **Backups**.
2. A aba **Gerenciar backups** mostra a frequência (no ensaio: **diário**) e a data do último.
3. Na aba **Restaurar e baixar**, a parte de **banco de dados** lista o `u294647749_mimoolab` com a data do último
   backup (do dia ou do dia anterior).
4. **Não clique em "Restaurar"** só para conferir: restaurar volta o banco inteiro para aquela data e **apaga
   todos os pedidos e cadastros feitos depois**.
- Se der errado: o banco não aparece, ou o último backup tem mais de 2 dias → abra um chamado no suporte da
  Hostinger e mande na thread a data mostrada (sem prints com dados de clientes).

**Restaurar** (só num desastre, e sabendo que o que veio depois do backup se perde):
1. `$PHP artisan down` (a loja não cria pedido no meio da restauração; o Mercado Pago reenvia os webhooks depois).
2. hPanel → Backups → **Restaurar e baixar** → banco `u294647749_mimoolab` → **Restaurar** na data escolhida.
3. Se as fotos dos produtos também se perderam, restaure os **arquivos** do site `api.mimoolab.com.br` na mesma
   tela (as fotos ficam em `~/site-mimo/backend/storage/app/public`).
4. `$PHP artisan mimoo:check-production` e `$PHP artisan up`. Pedidos pagos depois da data do backup existem só
   no Mercado Pago: confira um a um no painel do Mercado Pago.

Para **baixar** o backup do banco (botão de download na mesma aba): o arquivo tem dados pessoais de clientes (LGPD).
Só baixe se for restaurar ou testar a restauração no MariaDB local (`docs/ambiente-local-mariadb.md`), e **apague**
o arquivo baixado assim que terminar.

### Monitoramento de disponibilidade

UptimeRobot (plano grátis, checagem a cada 5 min), alertas para o seu e-mail pessoal e para
contato.mimoolab@gmail.com:

- `https://api.mimoolab.com.br/api/products` (HTTP, espera 200): passa pelo Laravel e pelo banco, então cai com o
  banco fora do ar e responde **503** em manutenção (`artisan down`);
- `https://mimoolab.com.br` (HTTP, espera 200).

**Não monitore `/up`:** no Laravel 13 a rota de saúde fica fora do modo manutenção
(`PreventRequestsDuringMaintenance::except($health)`), então `/up` responde 200 mesmo depois do `artisan down`
(achado no item 10 do ensaio, 2026-11-24) e também não consulta o banco. Ele continua útil só no 1.9, para ver
os cabeçalhos do servidor.

Fila parada (e-mails não saindo) ainda depende do `mimoo:check-production` à mão até o M-33.

## Depois de cada deploy

- `mimoo:check-production` com "Configuração de produção ok.".
- Loja abre, um produto abre, o frete calcula.
- `~/site-mimo/backend/storage/logs/laravel-<data>.log` sem erro novo.
