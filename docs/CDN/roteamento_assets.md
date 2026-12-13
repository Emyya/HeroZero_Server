# Roteamento de Assets — de onde vem cada coisa

Como o jogo carrega os assets (build HTML5 `257`, embarcado em
`server-laravel/public/index.html`). Vale para o fluxo
`beta.html (login) → / (jogo)`.

---

## 1. Mapa geral das origens

| Tipo de asset | Origem | Quem decide |
|---|---|---|
| Página do jogo | **Local** `/index.html` (rota `/` em `routes/web.php`) | servidor |
| JS do cliente e libs (`HeroZero.min.js`, Tween*, jQuery, standalone.js) | **Local** `/js/…` | `<script src>` no index.html |
| API do jogo | **Local** `POST /request.php` → `GameController::request` | `clientVars.urlRequestServer` |
| Login/registo fora do protocolo | **Local** `POST /beta-api` → `BetaApiController` | `beta.html` |
| Hora do servidor (topbar) | **Local** `GET /servertime` | `serverClock()` no index.html |
| Arte do runtime html5 (rootPath do lime/OpenFL) | **CDN oficial** `https://hz-static-2.akamaized.net/assets/html5` | `lime.embed(rootPath…)` — fora do urlCDN, vai sempre ao CDN |
| Todos os outros assets do jogo (`assets/spine/`, `assets/textures/`, `assets/i18n/`, `assets/data/`, `assets/sounds/`, …) | **Proxy local** `/cdn/…` → local se existir; senão `akamaized` e depois `hz-static-2.herozerogame.com` | `clientVars.urlCDN = location.origin + "/cdn/"` |

---

## 2. Arquitectura do proxy CDN (`/cdn/`)

`clientVars.urlCDN` aponta para `http://127.0.0.1:8000/cdn/` em vez do CDN
oficial. Todos os pedidos de assets do jogo passam pela rota Laravel:

```
GET /cdn/{path}   (routes/web.php)
```

### Fluxo por pedido

```
1. Cliente pede  GET /cdn/assets/textures/7a189f07.atlas
                         ↓
2. Laravel: $local = public_path("assets/textures/7a189f07.atlas")
                         ↓
3. file_exists($local)?
      SIM → response()->file($local)
            + Cache-Control: public, max-age=604800, immutable
            ← serve do disco, sem net; browser guarda 7 dias
      NÃO → file_get_contents(..., timeout=10s)
            1.º hz-static-2.akamaized.net, 2.º hz-static-2.herozerogame.com
            (caminho codificado com rawurlencode, mantendo as "/")
               ↓
            algum CDN respondeu?
               SIM → guarda em $local (mkdir recursivo se necessário)
                     → devolve ao cliente
                     + Cache-Control: public, max-age=604800, immutable
               NÃO → abort(404)
```

### Cache no browser

Todos os assets servidos pelo proxy (locais **ou** vindos do CDN) recebem:

```
Cache-Control: public, max-age=604800, immutable
```

- **`max-age=604800`** — 7 dias. O browser não volta a pedir o ficheiro
  durante esse período, mesmo que o servidor esteja acessível.
- **`immutable`** — elimina os pedidos de re-validação
  (`If-None-Match` / `If-Modified-Since`) enquanto o `max-age` for válido.
  Sem este flag, o browser enviava um pedido condicional a cada carregamento
  mesmo que tivesse o ficheiro em cache.
- Os nomes dos assets são hashes do conteúdo (ex.: `7a189f07…atlas`), por
  isso nunca mudam — não há risco de servir uma versão desatualizada.
- Para forçar re-download de tudo: **Ctrl+Shift+R** (hard refresh) ou limpar
  o cache do browser manualmente.

### Resultado prático

- **1.ª visita**: ficheiro local → PHP serve imediatamente; ficheiro no CDN
  → proxy faz download (timeout 10 s), guarda no disco, serve.
- **Visitas seguintes (até 7 dias)**: browser usa cache local — nenhum pedido
  chega ao servidor PHP.
- **Assets removidos do CDN e sem cópia local**: 404 (o jogo pode congelar
  nesse ecrã; solução: obter o ficheiro de outra fonte e copiar para
  `public/assets/`).

---

## 3. Arranque, passo a passo

1. **`beta.html`** — login/registo faz `POST /beta-api`; com sucesso guarda
   `{user_id, session_id, name}` em `localStorage.hz_session` e redireciona
   para `/?uid=..&sid=..&name=..`.
2. **`/`** — `routes/web.php` serve `public/index.html` com
   `response()->file()` + `Cache-Control: no-store` (nunca fica em cache no
   browser).
3. **Identidade** (`hzIdentity`, index.html): prioridade
   query string `?uid&sid&name` → `localStorage.hz_session` → convidado
   skelletonx (user 25328).
4. **Scripts locais**: jQuery, standalone.js, TweenLite/TweenMax,
   TimelineLite/TimelineMax e `HeroZero.min.js` (async, onload →
   `embedGame()`).
5. **Embarque**: `lime.embed("HeroZero.min", "appClient", w, h, {rootPath:
   appCDNUrl + "assets/html5", parameters: clientVars})` — o runtime
   OpenFL/lime vai buscar os recursos do build ao CDN oficial via `rootPath`
   (fora do nosso proxy); `clientVars.urlCDN` aponta para `/cdn/`.
6. **Boot do jogo**: `POST /request.php` (`autoLoginUser`) → respostas locais.
   Assets subsequentes passam todos pelo proxy `/cdn/`.

### clientVars relevantes (index.html)

```js
appCDNUrl        = "https://hz-static-2.akamaized.net/"
urlRequestServer = location.origin + "/request.php"
urlSocketServer  = ""
urlCDN           = location.origin + "/cdn/"   // proxy local
```

---

## 4. Estrutura física dos assets locais

```
server-laravel/public/
└── assets/
    ├── data/       → symlink relativo ../../../assets/data (constantes, pasta real na raiz)
    ├── i18n/<locale>/text.data
    ├── textures/   (atlas/ktx2/fnt da UI, nomes = hash)
    ├── spine/
    └── items/, sidekicks/, npc/, artifacts/, … (uma pasta por categoria, como no CDN)
```

- Qualquer ficheiro colocado em `public/assets/` é automaticamente
  priorizado sobre o CDN — sem tocar em listas nem em código.

### Repor a pasta de assets — `scripts/setup/download_assets.py`

```bash
python3 scripts/setup/download_assets.py --only textures --texture-fallback pl1
python3 scripts/setup/download_assets.py          # resto (~15 500 ficheiros, retomável)
```

- **Lista oficial:** `extendedConfig.assetVersions` da resposta `initEnvironment`
  capturada (`server-laravel/data/initEnvironment.json`), com
  `caminho → versão` para todas as imagens (`items/`, `sidekicks/`, `npc/`, …),
  `spine/`, `i18n/`, `data/constants_json.data`, mais `textures[].hashes`
  (atlas da UI por resolução 630/945). O cliente pede
  `urlCDN + "assets/" + caminho + "?" + versão`, e a rota `/cdn/` ignora a query.
- **Fora do manifesto** (o cliente pede-os pelo nome; o script tira-os do
  `HeroZero.min.js`): `sounds/*.mp3` (cerca de 220: literais, mais as vozes e os ataques
  de combate compostos em runtime, como `voice_male_hit1..6`, `battle_punch1..6` e
  `soundtrack_location<N>`) e `html5/basis_transcoder.wasm` (descodificador das
  `.ktx2`, que também passa pelo `/cdn/`). Os nomes compostos são candidatos e os
  404 desses são ignorados. `sounds/event_dungeon_battle_lost.mp3` é pedido pelo
  cliente, mas não existe em nenhum CDN (verificado em 2026-12-04).
- **Estrutura criada:** `public/assets/<categoria>/<ficheiro>`, igual ao CDN.
  As constantes ficam em `assets/data/` na raiz, lidas directamente por vários
  sistemas (Casino, Missiles, DailyLogin, …). `public/assets/data` passa a ser um
  symlink **relativo** para essa pasta, para funcionar também no contentor, que
  monta o projecto em `/workspace`. Um symlink absoluto do host não funcionaria lá.
- **CDNs** (no script e na rota `/cdn/`): `hz-static-2.akamaized.net` (o que o projecto usa) e, em caso de 404,
  `hz-static-2.herozerogame.com` (o CDN actual do jogo oficial, verificado em
  2026-12-04; o `akamaized` parece estar parado numa versão antiga).
- **Texturas da UI desaparecidas:** os pares `ui.atlas`/`ui.ktx2` com os hashes da
  captura (`7a189f07…`, `1f40d5e4…`, `28f36ed5…`, `e0a65283…`) já não existem em
  nenhum dos CDNs. O `--texture-fallback MUNDO` vai buscar a versão actual (cliente
  262) e grava-a com o nome do hash antigo. O atlas identifica a imagem pelo nome
  lógico (`meta.name = "ui"`), não pelo hash, por isso o par continua coerente.
  **Por validar no browser:** se algum sprite usado pelo cliente 257 mudou de nome
  na `ui` actual, o elemento correspondente pode aparecer em falta.
- **Versões:** os CDNs servem a versão mais recente, seja qual for a query. As
  `constants_json.data` e `text.data` descarregadas são, portanto, as actuais do jogo
  oficial e não necessariamente as da captura 257.
- O proxy cria subpastas (`mkdir -p`) conforme necessário.
- O symlink `data` é seguido pelo Apache/PHP do contentor e pelo `php artisan serve`.

### Selector de idioma (topbar do index.html)

- Dropdown com bandeiras (SVG inline): Português (`pt_BR`), English (`en_GB`),
  Français (`fr_FR`), Italiano (`it_IT`), Deutsch (`de_DE`).
- A escolha fica **só no browser** (`localStorage.hz_locale`); nada é gravado
  no servidor/BD. Ao escolher, a página recarrega com
  `clientVars.default_locale = hzLocale`, e o cliente carrega
  `assets/i18n/<locale>/text.data`.
- O cliente (`rf.refreshUser`) recarrega as traduções de `data.user.locale`
  (valor da BD, `pt_BR`) em **qualquer** resposta que traga o objecto `user`
  (login, `syncGame`, `getDailyBonusRewardData`, `startQuest`, ...), não só no
  login. Para não persistir nada, o wrapper de XHR do index.html
  (`hzApplyLocale`) reescreve esse campo em todas as respostas do
  `request.php`, só no browser (salta o `JSON.parse` quando a resposta não
  contém `"locale"`). A 1.ª versão só tratava as acções de login e o idioma
  voltava a `pt_BR` na primeira resposta seguinte com `user`.
- Limitação: o selector de idioma das definições do próprio jogo grava na BD,
  mas o wrapper continua a impor o idioma do selector da topbar.
- Os `text.data` de en_GB/fr_FR/it_IT/de_DE foram copiados do CDN oficial para
  `public/assets/i18n/` (pasta ignorada pelo git, como o resto dos assets).
- Por validar: impacto real no tempo de arranque no browser (medição offline:
  ~2 ms para reescrever um `autoLoginUser` de 125 KB).

---

## 5. Por que não o patch XHR nem Service Worker

Foram tentadas duas abordagens anteriores que não funcionaram:

**Patch `XMLHttpRequest.prototype.open`** (bloco `hzLocalTextures` no
index.html): o lime/OpenFL faz o carregamento de texturas dentro de um
**Web Worker**, cujo escopo é isolado do thread principal — o patch ao
prototype não chega lá.

**Service Worker**: em `127.0.0.1` alguns browsers não o activam; mesmo
quando registado, o SW fica em estado "waiting" na primeira carga e não
intercepta os pedidos a tempo.

A solução do proxy no servidor contorna ambos os problemas: independente do
mecanismo de rede do cliente (XHR, fetch, Worker), o pedido chega sempre ao
nosso servidor primeiro.

---

## 6. Troubleshooting rápido

| Sintoma | Causa provável | Remédio |
|---|---|---|
| Asset dá 404 em `/cdn/…` sem net | Ficheiro não está local e CDN inacessível | Obter o ficheiro e copiar para `public/assets/<path>` |
| Asset dá 404 em `/cdn/…` com net | Ficheiro removido do CDN | Idem; ou encontrar versão alternativa |
| `assets/html5` falha | rootPath ainda vai ao CDN oficial | Espelhar `assets/html5/` localmente e ajustar `rootPath` no index.html |
| Ícones de troféu 404 | `public/assets/artifacts/` em falta | `python3 scripts/setup/download_assets.py --only artifacts` |
| Pasta de assets perdida | — | `scripts/setup/download_assets.py` (secção 4) |
| `constants_json.data` corrompido | É ZLIB: usar `gzuncompress`, não `gzdecode` | Ver docs dos troféus |
