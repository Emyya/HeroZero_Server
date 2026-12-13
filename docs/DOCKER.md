# Stack local em Docker

A stack atual usa o `docker-compose.yml` da raiz. O Compose antigo em
`server-laravel/docker/` inclui este ficheiro para evitar duas configurações
incompatíveis. Antes, só o MySQL estava em Docker e `start.sh` lançava PHP e Node
no host. Agora:

| Serviço | Execução | Acesso no host |
|---|---|---|
| Jogo | Apache + PHP 8.4 | http://127.0.0.1:8080/beta.html |
| Admin | Apache + PHP 8.4 | http://127.0.0.1:8001 |
| Socket | Node 22 | porta 8090 |
| MySQL | MySQL 8.4 | porta 3308 |
| Bots | Python local, fora do Docker | GAME_URL aponta para 8080 |

A porta 8000 está ocupada pelo LibreNMS nesta máquina; não é usada pelo jogo.
Pode alterar-se a porta com `HZ_GAME_PORT=... bash start.sh`, ajustando também
`GAME_URL` dos bots. As portas desta stack são publicadas apenas em localhost.

## Arranque e paragem

```bash
bash start.sh
docker compose ps
docker compose logs -f game admin socket
bash stop.sh
```

Antes de subir os containers, o `start.sh` prepara o que fica fora do git:

- **`.env`**: se `server-laravel/.env` ou `admin-laravel/.env` não existirem, cria-os
  (permissões 600) com uma `APP_KEY` nova (`base64:` de 32 bytes aleatórios, gerada
  no host). O do jogo leva também `HZ_ENABLE_BETA_API=1`, sem o qual o `/beta-api`
  (registo/login do `beta.html`) responde 404 em modo produção. Num `.env` existente
  só preenche a `APP_KEY` se estiver vazia e não mexe em mais nada.
- **Assets**: `python3 scripts/setup/download_assets.py --check` (sem rede). Se faltar
  algo, corre o download com `--texture-fallback pl1` (retomável) e volta a verificar.
  Se continuarem a faltar constantes ou texturas da UI, pára com erro; para o resto
  deixa só um aviso, porque o proxy `/cdn/` tenta buscá-lo quando o jogo o pedir.
  `HZ_SKIP_ASSET_CHECK=1 bash start.sh` salta este passo. Ver
  [roteamento_assets.md](CDN/roteamento_assets.md).
- **BD**: avisa quando `docker/mysql-data` está vazio, porque o MySQL vai criar uma BD
  nova a partir do initdb.

Docker/Compose e `python3` (só para os assets) são as dependências do host. Dependências
Composer são instaladas dentro dos containers em volumes próprios. O código e
os assets são montados a partir do projeto. O utilizador PHP corresponde ao UID/GID
do utilizador que executa `start.sh`. Caches compilados ficam em volumes Docker.
Não se usa `php artisan serve` nem Node nativo para estes serviços.

O MySQL reutiliza `docker/mysql-data`; não há limpeza, recriação do diretório ou
restauro automático. Os scripts de initdb só se aplicam a uma pasta MySQL vazia.
`stop.sh` usa `docker compose stop` e preserva todos os volumes. O relógio partilha
`.run` com o host e o admin. O container do jogo acumula uptime monotónico em
`.run/game_clock.json`, com checkpoints atómicos a cada 250 ms; `stop.sh` não faz
cálculos com datas. Paragens e reinícios diretos pelo Docker também congelam o
relógio. Alterar a data/hora do PC não altera esse uptime. A data real só é usada
para definir o epoch inicial; avanços/recuos voluntários continuam pelo offset
do jogo. O admin e os bots leem o mesmo checkpoint, sem somar tempo desligado.
Se o processo morrer abruptamente, pode perder-se apenas o intervalo desde o
último checkpoint. A migração preserva o uptime acumulado antigo e ignora
`started_at`, pois a sessão antiga não pode ser reconstruída com segurança após
mudanças da data do host. O ficheiro `uptime_accumulated` continua atualizado
para compatibilidade; não é somado ao valor de `game_clock.json`.

### Velocidade do relógio

O relógio pode andar mais depressa do que o tempo real. Cada intervalo real é
multiplicado pela velocidade em vigor nesse intervalo, por isso mudar a
velocidade nunca faz o tempo já decorrido saltar. A velocidade fica em
`.run/clock_speed` (x1 se não existir) e é relida a cada checkpoint, sem
reiniciar o container:

```bash
bash scripts/setup/clock_speed.sh        # mostra a velocidade configurada e em vigor
bash scripts/setup/clock_speed.sh 12     # x12: um dia de jogo em 2 h reais
bash scripts/setup/clock_speed.sh 1      # tempo real
HZ_CLOCK_SPEED=12 bash start.sh          # define-a no arranque
```

Aceita de 0 (relógio parado) a 100. A velocidade em vigor aparece em
`game_clock.json` e no campo `clock_speed` de `GET /servertime`; os bots usam-na
para encurtar as esperas. Missões, energia, treinos, resets diários e temporadas
usam `GameTime`, por isso aceleram em conjunto. O cliente HTML5 conta as
contagens decrescentes com o relógio local, por isso um humano a jogar com
velocidade acima de x1 vê os temporizadores mais lentos do que o servidor até ao
próximo pedido. `reset_server.sh` apaga `.run`, por isso a velocidade volta a x1.

O arranque executa os preparadores idempotentes de adversário de tutorial e
casino de abertura dentro do container do jogo.

PHP liga ao MySQL em `db:3306`; o admin chama a API do jogo em `http://game`;
o jogo envia pushes para `http://socket:8090/push`. O browser usa os endereços
publicados no host. Tokens e passwords podem ser substituídos pelas variáveis
`HZ_SOCKET_TOKEN` e `HZ_MYSQL_PASSWORD`; a password deve corresponder à BD já
existente (mudar a variável não muda a password gravada no MySQL).

## Bots locais

### Reiniciar o servidor do zero

Com os bots parados, executar `bash reset_server.sh` na raiz. É uma operação
destrutiva, sem backup: limpa os dados de todas as tabelas de jogo, incluindo
contas, personagens, equipas, pagamentos e calendários. Preserva o schema e o
histórico técnico de migrações. Não apaga volumes nem a pasta MySQL.

Também remove o epoch, uptime, offset e velocidade do relógio e o estado e os
logs dos bots (`bots/state/`, `bots/logs/`). Planos antigos do sistema de bots
anterior, gerados na raiz e em `bots/`, também são removidos.
O script deixa os serviços parados. O relógio começa na data em que for executado
`bash start.sh` novamente; esse arranque prepara o adversário de tutorial e o
casino inicial de três dias. O reset não é executado automaticamente.

### Lançar os bots

Com a stack ligada: `python3 bot.py 300`. Nenhum bot é lançado
automaticamente pelo Compose ou pelo `start.sh`. Funcionamento, opções e
controlo de CPU/RAM em `bots/bots.md` (pasta fora do git).

## Validação desta migração

Validado em 2026-10-20: build das imagens, `start.sh` completo, jogo/admin/DB
healthy, cliente `/beta.html` HTTP 200, socket `/health` OK, SELECT 1 no MySQL a
partir de ambos os containers PHP e acesso ao socket pela rede interna.
`initEnvironment` e `initGame` assinados passaram pelo Python local na porta 8080.
Testes de bots: 86 passaram e um foi ignorado por HAR opcional ausente. Nenhuma
população de bots foi lançada. O preparador normal de arranque criou o adversário
de tutorial que faltava; não houve limpeza da BD nem criação de backups.

## Custo de CPU com populações de bots

`AssetCache` conserva catálogos imutáveis em memória por pedido e em APCu entre
pedidos Apache. O armazenamento nativo evita serializar/desserializar arrays em
cada leitura. A imagem instala APCu com 256 MiB partilhados e `apc.serializer=default`; se indisponível ou
sem espaço, mantém o fallback de ficheiros serializados. As entradas são
identificadas pelo caminho e mtime/tamanho do asset, com TTL de uma hora em APCu.
Os templates JSON de `Replay` usam a mesma cache antes de aplicar datas atuais.
Não se guarda estado vivo de saldos, personagens, guildas ou recompensas
nesta cache; os templates capturados continuam a ser apenas a base do formato.
Mudanças na lógica de construção dos catálogos devem incrementar o nome da
entrada (`*_vN`), como anteriormente no fallback em disco.

`Live::accountState` evita o carregamento inicial duplicado do personagem;
continua a carregar depois da sincronização dos torneios e a emitir todas as
coleções do protocolo. Não foram reduzidos limites de pedidos ou frequências
de ações dos bots. Teste offline: `scripts/testing/test_asset_cache.php`;
com `php -d apc.enable_cli=1` verifica também o ramo APCu.

Validação em 2026-10-24: 152 testes Python (1 ignorado), lint PHP e teste da
cache com/sem APCu. No microbenchmark sintético de 50 leituras, o armazenamento
APCu nativo demorou cerca de 10 ms contra 645 ms do ficheiro serializado.
É uma medição isolada da cache, não uma estimativa da redução global de CPU.
