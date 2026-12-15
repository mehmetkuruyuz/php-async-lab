#!/usr/bin/env bash
# PHP Async Lab yönetim betiği.
#
#   ./start.sh            her şeyi kur, başlat, kontrol et (varsayılan)
#   ./start.sh status     container'lar, yeniden başlama sayıları, son çıkış kodları
#   ./start.sh watch      çöken container'ları canlı izle (Ctrl+C ile çık)
#   ./start.sh reload     kod değişti: cache'i temizle, kalıcı worker'ları yeniden başlat
#   ./start.sh logs [x]   logları izle (x: servis adı, boşsa hepsi)
#   ./start.sh stop       durdur (veri ve imajlar kalır)
#   ./start.sh clean      durdur, container'ları ve imajları sil

set -euo pipefail
cd "$(dirname "$0")"

PANEL_PORT=8280
SERVERS=(php-fpm:8281 frankenphp:8282 frankenphp-worker:8283 roadrunner:8284 swoole:8285)
PERSISTENT=(frankenphp-worker roadrunner swoole)

if [ -t 1 ]; then
  RED=$'\e[31m' GREEN=$'\e[32m' YELLOW=$'\e[33m' DIM=$'\e[2m' BOLD=$'\e[1m' RESET=$'\e[0m'
else
  RED='' GREEN='' YELLOW='' DIM='' BOLD='' RESET=''
fi

say()  { printf '%s\n' "$*"; }
ok()   { printf '%s✓%s %s\n' "$GREEN" "$RESET" "$*"; }
warn() { printf '%s!%s %s\n' "$YELLOW" "$RESET" "$*"; }
die()  { printf '%s✗ %s%s\n' "$RED" "$*" "$RESET" >&2; exit 1; }

# Çıkış kodunu insan diline çevir. 128+N = N numaralı sinyalle öldü.
explain_exit() {
  case "$1" in
    0)   echo "normal kapandı" ;;
    1)   echo "hata ile çıktı (loglara bakın)" ;;
    2)   echo "Go runtime çöktü (FrankenPHP/RoadRunner içinde segfault ya da panic)" ;;
    137) echo "SIGKILL: bellek yetmedi (OOM) ya da zorla durduruldu" ;;
    139) echo "SIGSEGV: segfault, PHP eklentisi ya da sinyal handler'ı çökertti" ;;
    143) echo "SIGTERM: düzgün durduruldu" ;;
    *)   if [ "$1" -gt 128 ] 2>/dev/null; then echo "$(( $1 - 128 )) numaralı sinyalle öldü"; else echo "çıkış kodu $1"; fi ;;
  esac
}

check_docker() {
  command -v docker >/dev/null || die "docker bulunamadı"
  docker info >/dev/null 2>&1 || die "Docker çalışmıyor. OrbStack ya da Docker Desktop'ı açın."
  docker compose version >/dev/null 2>&1 || die "docker compose eklentisi yok"
}

# Port başka bir uygulamadaysa compose anlaşılmaz bir hata veriyor, önceden söyleyelim.
# Bizim container'larımız tutuyorsa sorun değil.
check_ports() {
  local busy=()
  for entry in "panel:$PANEL_PORT" "${SERVERS[@]}"; do
    local port=${entry#*:}
    if lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1; then
      if ! docker compose ps --format '{{.Ports}}' 2>/dev/null | grep -q ":$port->"; then
        busy+=("$port ($(lsof -nP -iTCP:"$port" -sTCP:LISTEN | awk 'NR==2 {print $1}'))")
      fi
    fi
  done
  [ ${#busy[@]} -eq 0 ] || die "Bu portlar başka bir uygulamada: ${busy[*]}"
}

check_files() {
  [ -f app/.env ] || die "app/.env yok. Doğru klasörde misiniz?"
  if [ ! -d app/vendor ]; then
    warn "app/vendor yok, ilk açılışta composer install çalışacak (birkaç dakika)"
  fi
}

# Her sunucuya /ping at, cevap gelene kadar en fazla $1 saniye bekle
smoke_test() {
  local timeout=${1:-60} failed=0
  say ""
  say "${BOLD}Sunucular${RESET}"
  for entry in "${SERVERS[@]}"; do
    local name=${entry%%:*} port=${entry#*:} body="" waited=0
    until body=$(curl -fsS --max-time 2 "http://localhost:$port/ping" 2>/dev/null); do
      waited=$((waited + 1))
      [ $waited -ge "$timeout" ] && break
      sleep 1
    done
    if [ -n "$body" ]; then
      local info
      info=$(curl -fsS --max-time 3 "http://localhost:$port/api/server" 2>/dev/null \
        | sed -E 's/.*"sapi":"([^"]*)".*"zts":(true|false).*/sapi=\1 zts=\2/' || true)
      ok "$(printf '%-18s :%s  %s' "$name" "$port" "$info")"
    else
      printf '%s✗%s %-18s :%s  cevap yok\n' "$RED" "$RESET" "$name" "$port"
      failed=1
    fi
  done
  return $failed
}

cmd_up() {
  check_docker
  check_files
  check_ports

  say "${BOLD}İmajlar derleniyor, container'lar başlıyor…${RESET} ${DIM}(ilk seferde Swoole derlemesi birkaç dakika sürer)${RESET}"
  if ! docker compose up -d --build --wait --wait-timeout 600; then
    warn "Bazı container'lar sağlıklı açılmadı:"
    cmd_status
    die "Ayrıntı için: ./start.sh logs <servis>"
  fi

  if smoke_test 30; then
    say ""
    ok "Hazır. Panel: ${BOLD}http://localhost:$PANEL_PORT${RESET}"
    say "${DIM}Çökme olursa container kendini yeniden başlatır. İzlemek için: ./start.sh watch${RESET}"
  else
    cmd_status
    die "Bazı sunucular cevap vermiyor. ./start.sh logs <servis>"
  fi
}

cmd_status() {
  say ""
  printf '%s%-20s %-10s %-9s %s%s\n' "$BOLD" "SERVİS" "DURUM" "YENİDEN" "SON ÇIKIŞ" "$RESET"
  local ids
  ids=$(docker compose ps -aq 2>/dev/null)
  [ -n "$ids" ] || { warn "Hiç container yok. ./start.sh ile başlatın."; return; }

  # RestartCount: restart politikası container'ı kaç kez ayağa kaldırdı. 0 değilse bir şey çökmüş.
  docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}} {{.State.Status}} {{.RestartCount}} {{.State.ExitCode}}' $ids \
    | sort | while read -r svc state restarts code; do
        local note="" color=""
        [ "$restarts" -gt 0 ] && color=$YELLOW
        [ "$state" = "exited" ] && [ "$code" != 0 ] && color=$RED
        [ "$code" != 0 ] && note=$(explain_exit "$code")
        # Ayaktaki container'ın çıkış kodu 0 görünür, önceki çökmenin sebebi loglarda
        [ "$state" = "running" ] && [ "$restarts" -gt 0 ] && note="$restarts kez çöküp geri geldi: ./start.sh logs $svc"
        [ "$svc" = "init" ] && [ "$code" = 0 ] && note="tek seferlik iş, bitti"
        printf '%s%-20s %-10s %-9s %s%s\n' "$color" "$svc" "$state" "$restarts" "$note" "$RESET"
      done
}

cmd_watch() {
  check_docker
  say "Çökmeler izleniyor ${DIM}(Ctrl+C ile çıkın)${RESET}"
  docker events --filter "label=com.docker.compose.project=php-async-lab" --filter event=die \
    --format '{{.Time}} {{index .Actor.Attributes "com.docker.compose.service"}} {{index .Actor.Attributes "exitCode"}}' \
    | while read -r ts svc code; do
        [ "$svc" = "init" ] || [ "$svc" = "cli" ] && continue
        printf '%s%s  %-18s çıkış %s: %s%s\n' "$RED" "$(date -r "$ts" '+%H:%M:%S')" "$svc" "$code" "$(explain_exit "$code")" "$RESET"
        say "${DIM}  son satırlar:${RESET}"
        docker compose logs --tail 5 --no-log-prefix "$svc" 2>&1 | sed 's/^/    /'
      done
}

cmd_reload() {
  check_docker
  say "Cache temizleniyor…"
  docker compose run --rm -q cli php bin/console cache:clear -q
  local running=()
  for svc in "${PERSISTENT[@]}"; do
    docker compose ps --services --status running 2>/dev/null | grep -qx "$svc" && running+=("$svc")
  done
  # Kalıcı worker'lar kodu bellekte tutuyor, yeni kodu ancak yeniden başlayınca görürler
  docker compose restart "${running[@]}" >/dev/null
  ok "Yeniden başladı: ${running[*]}"
  smoke_test 30
}

case "${1:-up}" in
  up|start) cmd_up ;;
  status)   check_docker; cmd_status ;;
  watch)    cmd_watch ;;
  reload)   cmd_reload ;;
  logs)     check_docker; shift; docker compose logs -f --tail 50 "$@" ;;
  stop)     check_docker; docker compose stop; ok "Durduruldu" ;;
  clean)    check_docker; docker compose down --rmi local --remove-orphans; ok "Container'lar ve yerel imajlar silindi" ;;
  -h|--help|help) sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//' ;;
  *) die "Bilinmeyen komut: $1 (./start.sh help)" ;;
esac
