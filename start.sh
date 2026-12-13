#!/usr/bin/env bash
# Stack Docker; os bots continuam no Python local.
set -euo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT"
export HZ_UID="$(id -u)" HZ_GID="$(id -g)"

# --- .env do Laravel (fora do git): sem APP_KEY todas as páginas dão 500 ---
gen_key() { printf 'base64:%s' "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"; }
ensure_env() { # ficheiro [linhas KEY=VAL só para um .env novo]
    local f="$1"; shift
    if [ ! -f "$f" ]; then
        printf 'APP_KEY=%s\n' "$(gen_key)" > "$f"
        for kv in "$@"; do printf '%s\n' "$kv" >> "$f"; done
        chmod 600 "$f"
        echo "Criado $f (APP_KEY nova${*:+; $*})"
    elif ! grep -q '^APP_KEY=.' "$f"; then
        if grep -q '^APP_KEY=' "$f"; then
            sed -i "s|^APP_KEY=.*|APP_KEY=$(gen_key)|" "$f"
        else
            printf 'APP_KEY=%s\n' "$(gen_key)" >> "$f"
        fi
        echo "APP_KEY gerada em $f"
    fi
}
# HZ_ENABLE_BETA_API=1: registo/login do beta.html (desligado em produção por omissão)
ensure_env server-laravel/.env HZ_ENABLE_BETA_API=1
ensure_env admin-laravel/.env

# --- Assets (fora do git): constantes, texturas da UI, imagens, sons ---
# HZ_SKIP_ASSET_CHECK=1 salta esta verificação.
if [ "${HZ_SKIP_ASSET_CHECK:-0}" != 1 ]; then
    if command -v python3 >/dev/null 2>&1; then
        rc=0; python3 scripts/setup/download_assets.py --check || rc=$?
        if [ "$rc" -ne 0 ]; then
            echo 'Assets em falta: a descarregar (retomável; da 1.ª vez ~330 MB, alguns minutos)...'
            python3 scripts/setup/download_assets.py --texture-fallback pl1 || true
            rc=0; python3 scripts/setup/download_assets.py --check || rc=$?
            if [ "$rc" -eq 2 ]; then
                echo 'ERRO: continuam a faltar assets essenciais (constantes ou texturas da UI).' >&2
                echo 'Verifique a ligação à internet e volte a correr: bash start.sh' >&2
                exit 1
            elif [ "$rc" -eq 1 ]; then
                echo 'Aviso: faltam alguns assets não essenciais; o proxy /cdn/ tenta-os quando o jogo os pedir.'
            fi
        fi
    elif [ ! -f assets/data/constants_json.data ]; then
        echo 'ERRO: faltam os assets e não há python3 para os descarregar (scripts/setup/download_assets.py).' >&2
        exit 1
    else
        echo 'Aviso: python3 não encontrado; não foi possível verificar os assets.'
    fi
fi

# --- Base de dados (docker/mysql-data, fora do git) ---
if [ -z "$(ls -A docker/mysql-data 2>/dev/null)" ]; then
    echo 'Aviso: docker/mysql-data está vazio: o MySQL vai criar uma BD nova a partir de'
    echo '       server-laravel/docker/initdb (sem contas nem progresso anteriores).'
fi

mkdir -p .run
if [ ! -f .run/epoch ]; then date +%s > .run/epoch; fi
if [ ! -f .run/uptime_accumulated ]; then echo 0 > .run/uptime_accumulated; fi
# HZ_CLOCK_SPEED=12 bash start.sh: relógio do jogo a x12. Sem a variável,
# mantém a velocidade guardada em .run/clock_speed (x1 se não existir).
if [ -n "${HZ_CLOCK_SPEED:-}" ]; then bash scripts/setup/clock_speed.sh "$HZ_CLOCK_SPEED" >/dev/null; fi
docker compose up -d --build --wait --wait-timeout 300
docker compose exec -T -u hzapp game php /workspace/scripts/setup/ensure_tutorial_player.php
docker compose exec -T -u hzapp game php /workspace/scripts/setup/ensure_opening_casino.php
echo "Jogo: http://127.0.0.1:${HZ_GAME_PORT:-8080}/beta.html"
echo 'Admin: http://127.0.0.1:8001 — Socket: 8090 — MySQL: 3308'
echo "Relógio do jogo: x$(if [ -f .run/clock_speed ]; then tr -d '[:space:]' < .run/clock_speed; else echo 1; fi) — mudar: bash scripts/setup/clock_speed.sh N"
echo 'Logs: docker compose logs -f — Parar: bash stop.sh'
