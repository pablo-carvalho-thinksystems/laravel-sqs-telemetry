# Laravel SQS Telemetry SDK

Um pacote Laravel projetado para capturar exceções (tratadas e não tratadas), interceptar requisições HTTP, monitorar queries de banco, comandos Artisan e operações de cache, enviando tudo de forma assíncrona (em lotes) para a AWS SQS sem bloquear o tempo de resposta da aplicação principal.

**Compatível com PHP 7.2+ e Laravel 6 até 13.**

## Compatibilidade

| Laravel | PHP     | Suporte |
|---------|---------|---------|
| 6.x     | 7.2+    | ✅ (sem HTTP Client timeline) |
| 7.x     | 7.2+    | ✅      |
| 8.x     | 7.3+    | ✅      |
| 9.x     | 8.0+    | ✅      |
| 10.x    | 8.1+    | ✅      |
| 11.x    | 8.2+    | ✅      |
| 12.x    | 8.2+    | ✅      |
| 13.x    | 8.3+    | ✅      |

Também roda em **Acorn (WordPress)**, que exige configuração específica — veja
[Hosts que não roteiam pelo kernel](#hosts-que-não-roteiam-pelo-kernel-acorn--wordpress).

> **Nota:** No Laravel 6, os listeners de HTTP Client (`ResponseReceived`, `ConnectionFailed`) não serão registrados, pois o HTTP Client foi introduzido no Laravel 7. Todas as demais funcionalidades (queries, cache, commands, exceptions) funcionam normalmente.

## Por que usar este SDK?

O PHP rodando no modelo tradicional FPM "morre" (é encerrado) ao final de cada requisição. Registros síncronos em serviços externos (como AWS) afetam diretamente o tempo de resposta para o usuário final, deixando a aplicação mais lenta.

Este SDK resolve esse problema usando um **Buffer (Singleton) em Memória**. As telemetrias capturadas (Requisições, Exceções, Queries, Commands, Cache) são armazenadas temporariamente em um array na memória da aplicação durante o processamento da requisição.

Somente **depois** que o Servidor Web envia a resposta de volta ao navegador do cliente (via FastCGI), o Laravel dispara o gancho do ciclo de vida chamado `app()->terminating()`. Este SDK registra um listener (ouvinte) exatamente nesse ponto para:
1. Recolher o array de itens armazenados na memória.
2. Agrupar em lotes (uma vez que a API da AWS SQS possui um limite de 10 mensagens por lote).
3. Executar o envio (I/O de rede) em background, de modo **totalmente não bloqueante** para a experiência do usuário.

Para aplicações executadas via **Laravel Octane**, o buffer é limpo sempre que as mensagens são enviadas, prevenindo *memory leaks* (vazamento de memória) entre as requisições.

Em **workers de fila** (`queue:work`, Horizon) o processo vive por horas e o `terminating()` só dispara quando ele morre. Por isso o buffer também é enviado **ao fim de cada job** (`SQS_TELEMETRY_FLUSH_AFTER_JOB`, ligado por padrão): exceções e logs de um job chegam à fila quando acontecem, e cada job tem seu próprio `request_id`.

## Instalação

```bash
composer require pablocarvalho/laravel-sqs-telemetry
```

Ou, para usar via *path repository* localmente:

```json
"repositories": [
    {
        "type": "path",
        "url": "../laravel-sqs-telemetry"
    }
],
```

## Configuração

Publique o arquivo de configuração e prepare suas variáveis de ambiente:

```bash
php artisan vendor:publish --tag=sqs-telemetry-config
```

Em seguida, adicione as variáveis necessárias ao seu arquivo `.env`:
```env
SQS_TELEMETRY_ENABLED=true
SQS_TELEMETRY_QUEUE_URL="https://sqs.us-east-1.amazonaws.com/123456789012/my-telemetry-queue"
AWS_ACCESS_KEY_ID="your-key"
AWS_SECRET_ACCESS_KEY="your-secret"
AWS_DEFAULT_REGION="us-east-1"
SQS_TELEMETRY_BATCH_SIZE=10

# Opcional: versão do código em execução (sha do git, tag da imagem).
# Vai em toda mensagem como `release`. Sem ela, cai em APP_RELEASE.
SQS_TELEMETRY_RELEASE="a1b2c3d"

# AI Configs (Opcional - Requer OpenAI Key)
SQS_TELEMETRY_AI_ENABLED=true
SQS_TELEMETRY_AI_API_KEY="sk-..."
```

## Custo por request

Cada request registrada termina com uma chamada de rede ao SQS. Em hosts que
mantêm a thread ocupada até o script acabar (FPM, FrankenPHP em modo clássico),
esse custo é de **thread**, não só de latência percebida — a resposta já saiu,
mas o worker continua preso. Três mecanismos existem para controlar isso.

### Timeouts do SQS

O envio acontece com o worker PHP ainda preso à request. Os padrões do SDK da
AWS são **sem timeout** e três tentativas: com a rede até a AWS pendurada, todo
worker ficaria parado no flush e a telemetria derrubaria o site. O pacote
configura limites curtos — perder um lote é a falha barata.

```env
SQS_TELEMETRY_CONNECT_TIMEOUT=1   # segundos para conectar
SQS_TELEMETRY_TIMEOUT=3           # segundos para a chamada inteira
SQS_TELEMETRY_RETRIES=1
```

Com esses padrões, um endpoint que não responde custa ~2s por flush no pior
caso. Onde nem isso é aceitável, use o transporte `redis` (abaixo).

### Transporte Redis + drain

Com `SQS_TELEMETRY_TRANSPORT=redis` a request só faz um `RPUSH` local (bem
abaixo de 1 ms) e o envio ao SQS sai dela por completo:

```bash
php artisan sqs-telemetry:drain            # via cron, a cada minuto
php artisan sqs-telemetry:drain --daemon   # ou como processo supervisionado
```

O que o drain garante:

- **Não roda sem fila configurada.** Se `SQS_TELEMETRY_QUEUE_URL` estiver vazia
  ou a telemetria desligada naquele host, ele aborta com erro e deixa o spool
  intacto — em vez de esvaziá-lo sem entregar nada.
- **Falha transitória volta para o spool** (rede, throttling), na ordem, e só o
  que não chegou: o que o SQS aceitou não é reenviado.
- **Mensagem que o SQS nunca vai aceitar não trava a fila.** Ela vai para a
  lista `<spool>:dead` (limitada por `SQS_TELEMETRY_SPOOL_DEAD_MAX_LENGTH`,
  padrão 1000) e o drain segue. Inspecione com `LRANGE sqs-telemetry:spool:dead 0 -1`.
- **Para entre lotes** ao receber SIGTERM/SIGINT (com `ext-pcntl`), terminando
  o lote em mãos antes de sair.

O `LPOP` e o envio não são atômicos: um `kill -9` entre os dois perde o lote em
mãos (até 10 mensagens).

### Sampling

A fração de requests que registram telemetria. O sorteio acontece **uma vez por
request, antes de qualquer listener trabalhar**, então uma request não sorteada
não paga quase nada: sem timeline, sem buffer, sem chamada ao SQS.

```env
SQS_TELEMETRY_SAMPLING_RATE=0.05          # 5% das requests
SQS_TELEMETRY_ALWAYS_RECORD_EXCEPTIONS=true
```

Exceções ignoram o sorteio por padrão — um erro nunca vale a pena descartar, por
mais agressivo que seja o sampling. Requests de console são sempre registradas
(são poucas e cada uma interessa individualmente).

### Limites de payload

O SQS limita uma chamada `SendMessageBatch` a **256 KB somando todas as
entradas**, então uma timeline gorda não só incha o payload: ela derruba o batch
inteiro, levando junto as outras mensagens. Os limites impedem que uma request
patológica custe as demais.

```env
SQS_TELEMETRY_MAX_TIMELINE_EVENTS=200     # importa em stacks com muitas queries
SQS_TELEMETRY_MAX_LOGS_PER_REQUEST=50
SQS_TELEMETRY_MAX_MESSAGE_BYTES=240000
```

Quando a timeline é cortada, um evento `timeline_truncated` entra no lugar com a
contagem do que foi descartado — uma timeline truncada que não avisa se lê como
uma timeline completa.

Se ainda assim a mensagem passar de `max_message_bytes`, a timeline emagrece
antes de qualquer campo ser descartado, porque a request pesada demais para
enviar é justamente a que alguém vai querer ler:

1. a origem de uma query (`source_*`) fica só na primeira vez em que ela aparece
   vinda daquele ponto do código — num N+1, a mesma pilha repetida duzentas
   vezes é quase todo o peso (`truncated_fields: timeline.origins`);
2. se não bastar, os eventos são cortados a partir de onde o espaço acaba, e o
   `timeline_truncated` conta o que ficou de fora (`timeline.events`). Início,
   fim e exceptions nunca são cortados.

Só quando o peso não está na timeline os campos mais pesados (`timeline`,
`payload`, `headers`, `ai_resolution_report`, `context`, `stack_trace`) são
descartados em ordem; se nem assim couber, strings longas (a `message` de um
log gigante, por exemplo) são cortadas. A mensagem sai com `truncated_fields`
listando o que foi mexido.

### Volume de logs

Cada linha de log registrada vira **uma mensagem SQS**. Em aplicações que logam
muito, suba o nível mínimo:

```env
SQS_TELEMETRY_MIN_LOG_LEVEL=warning   # padrão: debug (tudo)
```

### Origem das queries

Um SQL cru não diz qual controller, job ou relação o montou. Com
`db_source_location` (ligado por padrão) o evento `db_query` leva a origem no
`context`:

| Campo | O que é |
|---|---|
| `source_file`, `source_line` | Primeiro frame da aplicação (fora de `vendor/`). |
| `source_frames` | Esse frame e quem o chamou, do mais interno para o mais externo. Cada um tem `file`, `line` e `call` (`Classe::método`). |
| `source_model` | Model do Eloquent que montou a query. |
| `source_relation`, `source_parent` | Relação carregada e o model dono dela. |
| `source_lazy` | `true` em lazy load (`$order->items`), `false` em eager load (`with('items')`). |

Ler a pilha a cada query é caro, então ela só é lida nas queries que valem a
explicação:

```env
SQS_TELEMETRY_TIMELINE_DB_SOURCE=true                # false desliga tudo
SQS_TELEMETRY_TIMELINE_DB_SOURCE_THRESHOLD_MS=50     # query que levou 50 ms ou mais. 0 = toda query (só para depurar)
SQS_TELEMETRY_TIMELINE_DB_SOURCE_REPEAT=5            # o mesmo SQL pela 5ª vez na request (e a cada múltiplo de 5): N+1. 0 desliga
SQS_TELEMETRY_TIMELINE_DB_SOURCE_SAMPLE_RATE=0.05    # amostra aleatória das demais queries (0 a 1). 0 desliga
SQS_TELEMETRY_TIMELINE_DB_SOURCE_FRAMES=5            # quantos frames da aplicação enviar
SQS_TELEMETRY_TIMELINE_DB_SOURCE_ELOQUENT=true       # false pula model/relação (pilha mais barata)
```

A amostra existe porque uma query de 12 ms que roda em toda request não é lenta
nem repetida, e ainda assim pode ser a maior parte do tempo de banco: em poucas
requests a amostra mostra de onde ela vem.

Quando a pilha não tem código da aplicação (query disparada por um pacote), vão
os frames do pacote, com `source_vendor: true`.

Nenhum argumento da pilha é enviado: eles são lidos só para descobrir o nome da
relação.

## Uso

### 1. Rastreamento de Requisições HTTP (Middleware)

Adicione o middleware no seu HTTP Kernel ou grupo de Rotas.

**Laravel 6 até 10** — No arquivo `app/Http/Kernel.php`:
```php
protected $middlewareGroups = [
    'web' => [
        // ...
        \Pablocarvalho\SqsTelemetry\Middleware\SqsTelemetryBufferMiddleware::class,
    ],
    'api' => [
        // ...
        \Pablocarvalho\SqsTelemetry\Middleware\SqsTelemetryBufferMiddleware::class,
    ],
];
```

**Laravel 11** — No arquivo `bootstrap/app.php`:
```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->append(\Pablocarvalho\SqsTelemetry\Middleware\SqsTelemetryBufferMiddleware::class);
})
```

### 2. Rastreamento de Exceções

Registre no Handler principal para que as exceções não tratadas sejam absorvidas pelo buffer.

**Laravel 6 e 7** — No arquivo `app/Exceptions/Handler.php`, método `report()`:
```php
public function report(Throwable $exception)
{
    app(\Pablocarvalho\SqsTelemetry\Handlers\SqsExceptionHandler::class)->report($exception);
    parent::report($exception);
}
```

**Laravel 8 até 10** — No arquivo `app/Exceptions/Handler.php`, método `register()`:
```php
public function register(): void
{
    $this->reportable(function (\Throwable $e) {
        app(\Pablocarvalho\SqsTelemetry\Handlers\SqsExceptionHandler::class)->report($e);
    });
}
```

**Laravel 11** — No arquivo `bootstrap/app.php`:
```php
->withExceptions(function (Exceptions $exceptions) {
    $exceptions->report(function (\Throwable $e) {
        app(\Pablocarvalho\SqsTelemetry\Handlers\SqsExceptionHandler::class)->report($e);
    });
})
```

> **Exceptions tratadas (catch):** A partir da v1.0.7, exceptions logadas via `report($e)` ou `Log::error('msg', ['exception' => $e])` são capturadas automaticamente pelo listener `MessageLogged`, sem necessidade de configuração adicional.

> **Sem duplicação:** uma exception não tratada chega ao buffer por dois caminhos
> — o hook de report do host e o listener `MessageLogged`, quando o handler
> padrão a escreve no log. Os dois compartilham um registro e a mensagem sai uma
> vez só.

## Hosts que não roteiam pelo kernel (Acorn / WordPress)

Alguns hosts **bootam o framework mas não entregam a request ao HTTP kernel**.
O caso canônico é o Acorn dentro do WordPress. Duas coisas quebram ali, e cada
uma tem sua chave em `capture`.

### 1. A resposta é produzida depois do middleware

Na rota catch-all do WordPress o kernel roda em `after_setup_theme` e o
WordPress renderiza **depois**. Um middleware medindo na saída cronometra a
passagem do kernel, reporta timeline vazia e lê o status errado.

```env
SQS_TELEMETRY_DEFER_REQUEST=true
```

Com isso, duração, status e timeline são lidos quando o buffer drena no
`terminating()` — depois de a resposta real existir.

### 2. Paths que nunca chegam ao middleware

O Acorn chama `$kernel->bootstrap()` em toda request e **só depois** decide se
entrega a request ao kernel. Em `registerRequestHandler()` ele devolve ao
WordPress os paths que casam com `admin_url()`, `wp_login_url()`,
`wp_registration_url()`, `rest_url()` ou terminam em `.php`. Nesses casos os
listeners coletam normalmente, mas nenhum middleware roda — e a request sumiria
da fila.

Quais paths caem de fato nessa regra depende de como o servidor monta
`SCRIPT_NAME`/`PATH_INFO`, então não confie na lista de cabeça: numa instalação
Bedrock + FrankenPHP observamos `/wp-json/` caindo no fallback enquanto
`admin-ajax.php` e `wp-cron.php` passavam pelo middleware normalmente. É por
isso que toda mensagem carrega `capture_source` — é ele que diz qual mecanismo
capturou, e é assim que se descobre a divisão real no seu ambiente.

```env
SQS_TELEMETRY_FALLBACK_TO_SHUTDOWN=true
SQS_TELEMETRY_FINISH_REQUEST=true
```

Com o fallback ligado, a request é reconstruída das superglobais do PHP no
shutdown e sai marcada com `capture_source: shutdown` (as capturadas pelo
middleware saem como `middleware`). Elas não carregam informação de roteamento e
a timeline delas começa no boot, não no middleware.

`SQS_TELEMETRY_FINISH_REQUEST` chama `fastcgi_finish_request()` antes do envio,
liberando a resposta ao cliente. Vale **só** para esse caminho de fallback — no
caminho roteado o host já liberou a resposta e chamar de novo seria erro.
Qualquer saída escrita depois desse ponto é descartada, por isso é opt-in.

> **Depois de instalar em ambiente com cache quente**, rode
> `php artisan package:discover`. Se o manifesto de auto-discovery estiver
> desatualizado, o provider não é registrado e nada acontece — sem erro nenhum.

## Contexto adicional nas mensagens

Para carimbar toda mensagem com informação do host (tenant, release, pod), passe
o nome de uma classe que implemente `Contracts\ContextResolver`. É um nome de
classe, e não um closure, para o config continuar cacheável.

```php
// config/sqs-telemetry.php
'context' => [
    'resolver' => \App\Services\Telemetry\TenantContextResolver::class,
],
```

```php
use Pablocarvalho\SqsTelemetry\Contracts\ContextResolver;

class TenantContextResolver implements ContextResolver
{
    public function resolve(): array
    {
        return ['tenant' => DB_NAME, 'site_host' => parse_url(WP_HOME, PHP_URL_HOST)];
    }
}
```

O resolver roda **uma vez por flush**, não por mensagem, durante o teardown da
request — não deve lançar exceção nem fazer I/O. As chaves da própria mensagem
vencem as do resolver, para que ele não consiga sobrescrever, por exemplo, a
classe de uma exception.

## Contrato da mensagem (para quem escreve o consumidor)

Toda mensagem, de qualquer tipo, carrega este envelope:

| Campo | Para quê |
|---|---|
| `message_id` | UUID único por mensagem. **Use para deduplicar.** |
| `request_id` | UUID compartilhado por tudo que uma mesma request produziu. Use para correlacionar. |
| `sampling_rate` | Probabilidade com que esta mensagem foi selecionada. **Use como peso.** |
| `type` | `request`, `exception`, `command`, `log` ou `job`. |
| `release` | Versão do código que gerou a mensagem (`SQS_TELEMETRY_RELEASE`, ou `APP_RELEASE`). Ausente quando não configurada. Use para saber qual deploy introduziu um erro ou uma lentidão. |
| `user_id` | Id do usuário autenticado no guard padrão, no momento do envio. Ausente para visitante, em console e quando `SQS_TELEMETRY_CAPTURE_USER=false`. **Só o id**: nome e e-mail nunca saem da aplicação. Use para contar quantos usuários um erro atingiu. |
| `project` | Identificador da aplicação. |
| `timestamp` | ISO 8601, gerado na aplicação. Os eventos dentro de `timeline` trazem microssegundos (`2026-01-01T12:00:00.123456-03:00`). |

Mais o que o `ContextResolver` do host acrescentar (tenant, ambiente). Como
qualquer campo do envelope, `release` e `user_id` vencem o resolver, e perdem
para uma chave que a própria mensagem já traga.

Duas armadilhas que esses campos existem para evitar:

**O SQS entrega pelo menos uma vez.** A mesma mensagem pode chegar duas ou mais
vezes — é comportamento normal, não falha. Além disso, quando o `drain`
reenvia um lote após uma falha parcial, a mensagem vai para a fila de novo e
ganha um `MessageId` novo do próprio SQS, então deduplicar pelo id do SQS não
basta. Deduplique por `message_id`.

**Contagem sem peso mente.** Com `sampling_rate` em `0.05`, cada request
registrada representa vinte. "1.200 requests hoje" na verdade são ~24.000. O
peso vem por mensagem, e não é constante: runs de console e requests promovidas
por uma exception chegam com `sampling_rate` igual a `1.0`, porque foram
capturadas com certeza e não por sorteio. Multiplicar essas por vinte inflaria
a contagem de erros na mesma proporção. Percentis de latência calculados sobre
a amostra são estatisticamente honestos sem ponderação; contagens não são.

## O que é capturado?

### Request (Middleware ou fallback de shutdown)
- `url`, `method`, `ip`, `user_agent`
- `status_code`, `execution_time` (em ms)
- `timestamp`, `headers`, `payload` (veja [Redação de dados sensíveis](#redação-de-dados-sensíveis))
- `timeline` — eventos detalhados do ciclo de vida da request
- `capture_source` — `middleware` ou `shutdown`
- `route` — a rota como foi declarada, com barra inicial: `/users/{user}`, e não `/users/42`. Use para agrupar requests por endpoint. Ausente quando nenhuma rota casou e no fallback de shutdown.
- `route_name` — o nome da rota, quando ela tem um

### Exceptions (Handler + MessageLogged)
- `class`, `message`, `file`, `line`
- `url` (se via HTTP), `method`
- `timestamp`, `headers`, `payload`
- `stack_trace` (limitado a 10 linhas)
- `handled` — `true` se a aplicação capturou a exception (um `catch` que chama `report($e)` ou loga com `['exception' => $e]`); `false` se ninguém capturou e foi o framework que reportou (pipeline de rotas, kernel, worker de fila)
- `log_level` — nível do log (error, warning, etc.)
- `ai_resolution_report` (se o módulo de IA estiver ativado)

### Commands (Artisan)
- `command`, `exit_code`
- `execution_time` (em ms)
- `timestamp`, `timeline`

Comandos aninham (`migrate:fresh --seed` roda outros três; um controller pode
chamar `Artisan::call()`). Cada um gera sua entrada; a de um comando interno
traz só os eventos do trecho em que ele rodou. Só o comando mais externo de uma
execução de console reinicia a timeline e dispara o envio — um comando chamado
de dentro de uma request ou de um job não interrompe quem o chamou.

### Jobs (fila)

Cada job executado por um worker (`queue:work`, Horizon) gera uma mensagem
`type: job`. Jobs da conexão `sync` rodam dentro de quem os despachou e não
geram mensagem própria: o que eles fazem entra na timeline do dono.

- `job` — nome do job (a classe, ou o `displayName` de listeners e notificações enfileirados)
- `queue`, `connection`
- `status` — `processed`, `failed` ou `released` (devolvido à fila: pelo próprio job com `$this->release()`, ou depois de uma exception com tentativas restantes)
- `attempts` — tentativa atual
- `execution_time` (em ms), `timestamp`
- `timeline` — o que o job fez, de `job_start` a `job_finished`
- `exception_class`, `exception_message` — quando o job falhou ou foi devolvido depois de uma exception

A mensagem do job sai no mesmo envio que tudo o que o job produziu (logs,
exceptions), com o mesmo `request_id`. Uma mensagem por execução: um job
devolvido à fila e executado de novo gera uma mensagem por tentativa.

Em versões do Laravel sem o evento `JobReleasedAfterException` (antes da 10),
um job que lançou exception e voltou à fila é registrado como `released` quando
o worker pega o próximo job ou volta ao loop.

Desligue com `SQS_TELEMETRY_TIMELINE_JOBS=false`.

### Timeline (automático)

Cada request/command/job captura um timeline detalhado com:

| Evento | Descrição |
|--------|-----------|
| `db_query` | Queries SQL com tempo de execução, connection, database e **bindings** (credenciais mascaradas — veja [Bindings de query](#bindings-de-query)) |
| `http_request` / `http_request_failed` | Chamadas HTTP externas (Laravel 7+). O `context` traz `method`, `url` (já redigida), `host` e `status` (ou `error`) |
| `cache_hit` / `cache_miss` / `cache_write` / `cache_forget` | Operações de cache. O `context` traz a `key` |
| `job_queued` | Job despachado para uma fila. O `context` traz `job`, `connection` e, a partir do Laravel 10, `queue` |
| `exception` | Exceptions capturadas durante a execução |
| `command_start` / `command_finished` | Início e fim de comandos Artisan |
| `job_start` / `job_finished` | Início e fim de um job executado por um worker |

A `description` de cada evento continua no mesmo formato de antes
(`GET https://…`, `Cache hit: chave`), para consumidores que ainda a leem.
Prefira o `context`.

## Redação de dados sensíveis

Uma lista só (`redact.keys`) vale para os caminhos de captura: payload, headers, query
string das URLs, contexto de log e chaves de cache (os bindings de query têm
regras próprias, por coluna — veja abaixo). O
casamento é por **substring** no nome em minúsculas (com `-` lido como `_`), em
**qualquer profundidade**: `token` cobre `_token`, `access_token`,
`X-CSRF-Token` e `user[remember_token]`.

Lista padrão: `password`, `passwd`, `secret`, `token`, `api_key`, `apikey`,
`authorization`, `cookie`, `session`, `signature`, `credential`, `private_key`,
`php_auth_pw`, `card_number`, `cardnumber`, `cvv`, `cvc`, `cpf`, `cnpj`.

```env
SQS_TELEMETRY_REDACT_KEYS=rg_numero,pix_chave   # acrescenta à lista padrão
```

| Onde | O que acontece |
|---|---|
| `payload` | o valor vira `********` (a chave fica, para a presença continuar visível) |
| `headers` | o header é removido |
| `url` (request, exception, log, `http_request` da timeline) | `?token=abc` vira `?token=[REDACTED]`; `user:senha@host` vira `[REDACTED]@host` |
| contexto de log | o valor vira `[REDACTED]`; objetos viram o nome da classe |
| chaves de cache | chaves com nome sensível, ou com cara de ID de sessão (40 alfanuméricos), viram `[REDACTED]` |
| mensagem de `QueryException` | sai o erro do driver + o SQL com `?`, sem os valores interpolados |

O que **não** é coberto: segredo no *path* da URL (`/reset-password/{token}`),
segredo escrito literalmente no texto de um log ou de uma exception, e valores
literais dentro do SQL (`where token = 'abc'` sem binding).

IP, user agent e o id do usuário são dados pessoais; dá para deixá-los fora da
fila:

```env
SQS_TELEMETRY_CAPTURE_IP=false
SQS_TELEMETRY_CAPTURE_USER_AGENT=false
SQS_TELEMETRY_CAPTURE_USER=false
```

Do usuário, o pacote só envia o id (`user_id`), nunca nome ou e-mail. É o
mínimo para contar quantos usuários um erro atingiu; quem precisar do nome
resolve o id do lado do consumidor, com o acesso que já tem.

### Bindings de query

Os parâmetros vão junto com cada query para que o consumidor consiga
reexecutá-la (EXPLAIN, reescritas). **Só credenciais** são trocadas por
`[REDACTED]`; todo o resto segue como está, inclusive em tabelas como `users`
e `sessions`.

Cada `?` é pareado com a coluna a que se refere, lida do próprio SQL: lista de
colunas do `INSERT` (inclusive várias linhas), `col = ?` e demais operadores
de comparação, `col in (?, ?)` e `col between ? and ?`. `?` dentro de literal
e o `??` do jsonb não contam como parâmetro. Um `?` que não dá para parear
mantém o valor.

Mascarados por padrão (`config/sqs-telemetry.php`, chave `redact`):

- qualquer coluna cujo nome **contém** `password`, `passwd`, `secret`,
  `token` (cobre `remember_token`), `api_key`, `apikey`, `recovery_code`,
  `cpf`, `cnpj`, `card_number`, `credit_card`, `cvv`;
- na tabela de sessões (`sessions` e a de `session.table`), as colunas `id` e
  `payload`: o id **é** a credencial do navegador, e o payload carrega o token
  CSRF e o hash de login.

Se o seu `config/sqs-telemetry.php` foi publicado antes da v1.3.2, ele não tem
a chave `redact` — os padrões acima valem mesmo assim. Para acrescentar
colunas, copie o bloco `redact` da config do pacote.

> **Não filtre os parâmetros na aplicação.** Um `Transport` próprio que
> apaga os `bindings` de tabelas inteiras deixa a query impossível de
> reexecutar no consumidor. Se faltar alguma coluna sensível, acrescente-a em
> `redact.columns` ou `redact.table_columns`.

Para não enviar parâmetro nenhum:

```env
SQS_TELEMETRY_TIMELINE_DB_BINDINGS=false
```

```json
{
    "type": "db_query",
    "description": "insert into \"users\" (\"name\", \"email\", \"password\") values (?, ?, ?)",
    "duration_ms": 2.0,
    "context": {
        "connection": "pgsql",
        "database": "meu_banco",
        "bindings": ["John", "john@example.com", "[REDACTED]"]
    }
}
```

## Análise de Exceções por Inteligência Artificial

A aplicação integra a API da OpenAI para gerar resoluções detalhadas (Code Scan e context injection).
Se você habilitar, a varredura buscará a linha exata no seu código local (`app/`, etc.) de onde o stacktrace alertou o erro, obtendo linhas de antes e de depois, enviando as para a IA e gerando orientações em Markdown para facilitar a resolução dentro do seu Client / Relatórios.

**O que sai da sua infraestrutura:** a mensagem da exception, caminhos de
arquivo e ~30 linhas do seu código-fonte ao redor da linha do erro são enviados
a um terceiro (OpenAI por padrão). Avalie antes de ligar.

A chamada é feita **quando o buffer drena, depois de a resposta sair** — o
usuário não espera por ela; o worker PHP sim, por até `SQS_TELEMETRY_AI_TIMEOUT`
segundos (padrão 10).

Há um limite de **uma análise por exception distinta (classe + arquivo + linha)
a cada `SQS_TELEMETRY_AI_THROTTLE_SECONDS`** (padrão 300), usando o cache da
aplicação. Sem ele, uma queda de banco — a mesma exception em toda request —
vira uma chamada paga por request. As demais ocorrências chegam com
`ai_resolution_report` nulo.

O relatório é Markdown gerado a partir de texto que um atacante pode
influenciar (a mensagem da exception). Sanitize ao renderizar no consumidor.

## Configurações do Timeline

Todas as opções de timeline podem ser configuradas no arquivo `config/sqs-telemetry.php`:

```php
'timeline' => [
    'db'                 => env('SQS_TELEMETRY_TIMELINE_DB', true),
    'db_bindings'        => env('SQS_TELEMETRY_TIMELINE_DB_BINDINGS', true), // parâmetros das queries, com credenciais mascaradas
    'db_source_location' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE', true), // origem da query: pilha, model e relação
    'db_source_threshold_ms' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_THRESHOLD_MS', 50), // 0 = toda query
    'db_source_repeat'   => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_REPEAT', 5), // mesmo SQL repetido na request
    'db_source_sample_rate' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_SAMPLE_RATE', 0.05), // amostra das demais
    'db_source_frames'   => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_FRAMES', 5),
    'db_source_eloquent' => env('SQS_TELEMETRY_TIMELINE_DB_SOURCE_ELOQUENT', true),
    'http'               => env('SQS_TELEMETRY_TIMELINE_HTTP', true),
    'cache'              => env('SQS_TELEMETRY_TIMELINE_CACHE', true),
    'commands'           => env('SQS_TELEMETRY_TIMELINE_COMMANDS', true),
    'exceptions'         => env('SQS_TELEMETRY_TIMELINE_EXCEPTIONS', true),
    'logs'               => env('SQS_TELEMETRY_TIMELINE_LOGS', true),
    'jobs'               => env('SQS_TELEMETRY_TIMELINE_JOBS', true), // job_queued + mensagem `job`
],
```

Um evento `timeline_truncated` é acrescentado quando o limite de eventos é
atingido, com a contagem do que ficou de fora.

