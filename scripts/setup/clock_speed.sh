#!/usr/bin/env bash
# Velocidade do relógio do jogo (1 = tempo real; 12 = um dia de jogo em 2 h reais).
#   bash scripts/setup/clock_speed.sh        mostra a velocidade configurada e a em vigor
#   bash scripts/setup/clock_speed.sh 12     passa a x12 (a quente, sem reiniciar)
#   bash scripts/setup/clock_speed.sh 1      volta ao tempo real
#   bash scripts/setup/clock_speed.sh 0      congela o relógio
# Só afeta o tempo daqui para a frente; o tempo já decorrido não muda.
set -euo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
RUN="$ROOT/.run"
FILE="$RUN/clock_speed"
MAX=100

show() {
    local configured=1 active='?'
    [[ -f "$FILE" ]] && configured="$(tr -d '[:space:]' < "$FILE")"
    if [[ -f "$RUN/game_clock.json" ]]; then
        active="$(grep -o '"speed":[0-9.eE+-]*' "$RUN/game_clock.json" | cut -d: -f2 || true)"
        [[ -n "$active" ]] || active=1
    fi
    echo "Velocidade configurada: x$configured"
    echo "Velocidade em vigor:    x$active (aplicada pelo container do jogo em ~0,25 s)"
    if [[ "$configured" =~ ^[0-9]+([.][0-9]+)?$ ]] && awk -v s="$configured" 'BEGIN{exit !(s>0)}'; then
        awk -v s="$configured" 'BEGIN{printf "Um dia de jogo = %.2f h reais\n", 24/s}'
    fi
}

if [[ $# -eq 0 ]]; then show; exit 0; fi
value="${1/,/.}"
if ! [[ "$value" =~ ^[0-9]+([.][0-9]+)?$ ]] || ! awk -v s="$value" -v m="$MAX" 'BEGIN{exit !(s>=0 && s<=m)}'; then
    echo "Velocidade inválida: '$1' (usar um número entre 0 e $MAX)." >&2
    exit 1
fi
mkdir -p "$RUN"
tmp="$FILE.$$.tmp"
printf '%s\n' "$value" > "$tmp"
mv -f -- "$tmp" "$FILE"
sleep 0.6  # um checkpoint do relógio (250 ms) para a velocidade entrar em vigor
show
