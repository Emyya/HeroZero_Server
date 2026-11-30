# HeroZero_Server — instructions for agents

## Project and communication

Private server for **Hero Zero**, compatible with the official HTML5 client
(version 257). Reimplements the HTTP protocol `POST /request.php`, the
`{data, error}` envelope, the `md5(action + salt + user_id)` signature and the real-time socket.

- Read the relevant documents in `docs/` before changing a feature;
  there is no need to load all the documentation for every task.
- When implementing, make changes and tests proportional to the risk.
  When analysing or diagnosing, do not change data/code without a request for a fix.
- Preserve existing changes and do not touch features outside the request.
- Do not delegate to subagents without an explicit request from the user.

## Structure

| Path | Contents |
|---|---|
| `server-laravel/actions/` | Handlers for client actions |
| `server-laravel/app/HeroZero/` | Game core: Router, Live, Character and systems |
| `server-laravel/data/` | Protocol fixtures and reference data |
| `server-laravel/public/` | HTML5 client and served assets |
| `assets/` | Assets and constants available at the root |
| `server-laravel/docker/initdb/` | MySQL schema and seeds |
| `docker-compose.yml` | MySQL; persistent data in `docker/mysql-data/` |
| `socket-server/` | Real-time socket |
| `admin-laravel/` | Admin panel |
| `scripts/testing/` | Setup, migration and test scripts |
| `docs/` | Technical documentation and bug log |

The compose file exposes MySQL on port 3308. Do not assume Docker/DB are
accessible in the session; check when needed and report real limitations.
Never delete volumes, recreate the DB or change Docker permissions to work around access.

## Sources for understanding the game

- JavaScript: `server-laravel/public/js/HeroZero.min.js`.
- Constants: `assets/data/constants_json.data`, also available at the
  equivalent path under `server-laravel/public/assets/data/` when present.
  They are zlib-compressed JSON, not directly searchable JSON text.
- HARs/images provided by the user: analyse requests, responses and
  visual behaviour. In a HAR, the response text may be base64-encoded.
- Do not expose tokens, cookies, `auth`, session IDs or other sensitive data
  present in captures/configuration.
- Preserve field names, JSON types, states and error codes expected
  by the client. Do not invent meanings for enums or factors without evidence.
- Distinguish official data, inferences and local balancing. If the formula
  does not exist in the client/constants, do not present an approximation as official.
- Prefer backend fixes. Edit the minified bundle only when the problem
  is genuinely in the client and within the scope of the request.
- Check login (`autoLoginUser`), normal state (`Live::accountState`) and
  partial responses: not all of them go through the same path. Include the collections
  referenced by ID before the client draws the objects.

## DB, rewards and scripts

- Validate ownership, state, level, balance, capacity and compatibility.
- Prize delivery, resource consumption and claim marking must be
  atomic, with locks/transactions and protection against duplicate claims.
- When a transaction already exists, use a savepoint instead of starting another.
- Do not run DDL inside game transactions: MySQL may perform an implicit commit.
- Schema changes need an idempotent migration for existing
  installations and an update to the initial schema when applicable. Changing only
  initdb does not update an already-created DB.
- Test scripts should accept the hero's name when possible, validate targets,
  explain effects and avoid forcing the user to look up IDs or write SQL.
- Persistent setup operations must be explicit. Integration tests
  should prefer rollback; relevant resets should keep a backup when possible.
- Use the game clock (`GameTime`) and the system's appropriate calendar/timezone;
  do not silently mix real dates with simulated dates.

## Verification and documentation

- Run `php -l` on changed PHP files and the relevant available tests.
- Separate offline tests, tests with mocked PDO, MySQL integration and manual
  confirmation by the user. Success in one of them does not prove success in the others.
- Read the test output: bootstrap/exception handlers may produce errors
  even when the process returns exit code zero.
- If there is no DB access, prepare tests/scripts and state what remains
  pending; do not claim the integration was validated.
- Update the feature's documents when rules or protocol change.
- In `docs/bugs_encontrados.md`, search before adding. Update an
  existing entry when it is the same bug; for a new one, use a unique ID and keep
  the structure `[Sintoma]`, `[Causa]`, `[Correcção]`, `[Validação]`, `[Ficheiros]`.
- New features and helper scripts are not automatically bugs.
  Do not record merely suspected problems as fixed.
- Do not attribute work to a model whose identity has not been confirmed.

## Entry-point documentation

- Architecture: [SERVER_DESIGN.md](docs/SERVER_DESIGN.md).
- Protocol: [PROTOCOL.md](docs/PROTOCOL.md), [RESPONSE_SCHEMA.md](docs/RESPONSE_SCHEMA.md).
- Mapping: [Mapping.md](docs/Mapping.md); status: [Features.md](docs/Features.md).
- Bugs: [bugs_encontrados.md](docs/bugs_encontrados.md).
- Production: [PRODUCTION_AUDIT.md](docs/PRODUCTION_AUDIT.md).
- Missions: [geral.md](docs/missoes/geral.md), [chamadas_emergencia.md](docs/missoes/chamadas_emergencia.md).
- Seasons: [atual.md](docs/seasons/atual.md), [implementar.md](docs/seasons/implementar.md).
- Equipment/pet modifications: [implementacao.md](docs/modificações/implementacao.md).
- Items/thrift shop: `docs/shop_items/`, especially `geracao_itens.md` and `lojas.md`.
- Pets: `docs/sidekicks/`; training: `docs/treinos/`.
- League: [league.md](docs/league/league.md).
- Guild: [README.md](docs/Guilda/README.md).
- Trophies: [implementacao.md](docs/trofeus/implementacao.md).
- Hideout: `docs/hideout/`.

