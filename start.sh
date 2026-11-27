#!/usr/bin/env bash
# One-shot local launcher for the rapord backend (no docker compose needed).
#
#   ./start.sh          start db + ml + web (+ worker), then print the admin URL
#   ./start.sh stop     stop web, worker and ml (the database keeps its data)
#   ./start.sh restart  stop and start web, worker and ml again
#   ./start.sh worker   start only the background indexing worker
#
# Requirements: docker (for PostgreSQL + the PHP and ml runtimes), models cached
# under ~/.cache/rapord/models or reachable via the URLs in ml/harrier_ml/config.py.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP="$ROOT/app"
ENV_FILE="$ROOT/.env"
MODELS_DIR="${RAPORD_MODELS:-$ROOT/var/models}"
WEB_PORT="${WEB_PORT:-8088}"
ML_PORT="${ML_PORT:-7124}"
WS_PORT="${WS_PORT:-8090}"
PG_PORT="${PG_PORT:-5544}"

log() { printf '\033[36m[rapord]\033[0m %s\n' "$*"; }
die() { printf '\033[31m[rapord] %s\033[0m\n' "$*" >&2; exit 1; }

need() { command -v "$1" >/dev/null 2>&1 || die "нужен $1 в PATH"; }

image_id() { docker image inspect -f '{{.Id}}' "$1" 2>/dev/null || true; }
running() { [ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null || echo false)" = "true" ]; }

stop_all() {
    log "останавливаю web, worker, ml"
    docker rm -f rapord-web rapord-worker rapord-ml rapord-ws >/dev/null 2>&1 || true
}

ensure_db() {
    running rapord-pg && return
    log "поднимаю PostgreSQL + pgvector на порту $PG_PORT"
    docker rm -f rapord-pg >/dev/null 2>&1 || true
    docker run -d --name rapord-pg \
        -e POSTGRES_USER=rapord -e POSTGRES_PASSWORD=rapord -e POSTGRES_DB=rapord \
        -p "$PG_PORT:5432" pgvector/pgvector:pg16 >/dev/null
    for _ in $(seq 1 60); do
        docker exec rapord-pg pg_isready -U rapord -d rapord >/dev/null 2>&1 && break
        sleep 1
    done
    docker exec rapord-pg pg_isready -U rapord -d rapord >/dev/null || die "PostgreSQL не поднялся"
}

ensure_images() {
    docker image inspect rapord-app:dev >/dev/null 2>&1 || { log "собираю PHP-образ"; docker build -q -t rapord-app:dev "$APP"; }
    if docker image inspect rapord-ml:dev >/dev/null 2>&1; then
        # The image is rebuilt only when requirements or the ml sources changed.
        if [ -n "$(find "$ROOT/ml/harrier_ml" "$ROOT/ml/requirements.txt" -newer "$ROOT/ml/.image-stamp" 2>/dev/null | head -1)" ]; then
            log "ml-код изменился — пересобираю образ"
            docker build -q -t rapord-ml:dev "$ROOT/ml" && touch "$ROOT/ml/.image-stamp"
        fi
    else
        log "собираю ml-образ (несколько минут)"
        docker build -q -t rapord-ml:dev "$ROOT/ml" && touch "$ROOT/ml/.image-stamp"
    fi
}

ensure_env() {
    if [ ! -f "$ENV_FILE" ]; then
        log "создаю .env из .env.example"
        cp "$ROOT/.env.example" "$ENV_FILE"
        sed -i -E "s|^DATABASE_URL=.*|DATABASE_URL=postgres://rapord:rapord@127.0.0.1:$PG_PORT/rapord|" "$ENV_FILE"
        sed -i -E "s|^ML_URL=.*|ML_URL=http://127.0.0.1:$ML_PORT|" "$ENV_FILE"
        sed -i -E "s|^STORAGE_PATH=.*|STORAGE_PATH=/project/storage/uploads|" "$ENV_FILE"
        sed -i -E "s|^APP_URL=.*|APP_URL=http://localhost:$WEB_PORT|" "$ENV_FILE"
        sed -i -E "s|^ML_TASK_TOKEN=.*|ML_TASK_TOKEN=$(openssl rand -hex 16 2>/dev/null || echo devtoken)|" "$ENV_FILE"
        sed -i -E "s|^WS_PORT=.*|WS_PORT=$WS_PORT|" "$ENV_FILE"
        sed -i -E "s|^WS_SECRET=.*|WS_SECRET=$(openssl rand -hex 24 2>/dev/null || echo devwssecret)|" "$ENV_FILE"
    fi
    mkdir -p "$ROOT/storage/uploads" "$APP/var/sessions"
    chmod 775 "$ROOT/storage" "$ROOT/storage/uploads" 2>/dev/null || true
    mkdir -p "$ROOT/storage/uploads/$(date +%Y/%m)" && chmod 775 "$ROOT/storage/uploads/$(date +%Y/%m)"
    docker run --rm -v "$ROOT/storage":/s --entrypoint sh rapord-app:dev -c 'chown 1000:1000 /s /s/uploads /s/uploads/* /s/uploads/*/* 2>/dev/null; chmod 775 /s /s/uploads /s/uploads/* /s/uploads/*/* 2>/dev/null; chmod 664 /s/uploads/*/*/* 2>/dev/null' >/dev/null 2>&1 || true

    if ! grep -qE '^ADMIN_PASSWORD_HASH=.+"' "$ENV_FILE"; then
        local password="${RAPORD_ADMIN_PASSWORD:-}"
        if [ -z "$password" ]; then
            die "задайте пароль админа: RAPORD_ADMIN_PASSWORD='...' ./start.sh
  (имя папки по умолчанию — тестовый пароль, для теста сойдёт)"
        fi
        local hash
        hash="$(docker run --rm -e PW="$password" rapord-app:dev php -r 'echo password_hash(getenv("PW"), PASSWORD_ARGON2ID);')"
        [ -n "$hash" ] || die "не смог посчитать hash пароля"
        python3 - "$ENV_FILE" "$hash" <<'PY'
import re, sys
path, value = sys.argv[1], sys.argv[2]
text = open(path).read()
line = 'ADMIN_PASSWORD_HASH="' + value + '"'
if re.search(r'^ADMIN_PASSWORD_HASH=.*$', text, re.M):
    text = re.sub(r'^ADMIN_PASSWORD_HASH=.*$', line, text, flags=re.M)
else:
    text += '\n' + line + '\n'
open(path, 'w').write(text)
PY
        log "пароль админа записан в .env (ADMIN_PASSWORD_HASH)"
    fi
}

app_cmd() {
    docker run --rm --network host -e RAPORD_ENV=/project/.env \
        -v "$APP":/app -v "$ROOT":/project -w /app rapord-app:dev php "$@"
}

ensure_schema() {
    app_cmd bin/console migrate >/dev/null
    app_cmd bin/console admin:bootstrap
    app_cmd bin/console storage:prepare >/dev/null
}

start_ml() {
    local image
    image="1000 90 98 955 956 983 985 986 988 989 995 998 1000image_id rapord-ml:dev)"
    running rapord-ml && [ "1000 90 98 955 956 983 985 986 988 989 995 998 1000docker inspect -f '{{.Image}}' rapord-ml 2>/dev/null)" = "" ] && return
    log "запускаю ml-сервис (первый старт скачивает ~343 МБ модели в $MODELS_DIR)"
    docker rm -f rapord-ml >/dev/null 2>&1 || true
    docker run -d --name rapord-ml --network host \
        -e PRELOAD_ON_STARTUP=true \
        -e MODEL_DIR=/models \
        -e MODEL_URL=https://models.curiosity.ai/harrier-oss-v1-270m-onnx/model_quantized.onnx \
        -e MODEL_DATA_URL=https://models.curiosity.ai/harrier-oss-v1-270m-onnx/model_quantized.onnx_data \
        -v "$MODELS_DIR":/models \
        --entrypoint uvicorn \
        rapord-ml:dev harrier_ml.main:app --host 127.0.0.1 --port "$ML_PORT" >/dev/null
    log "модель грузится в фоне; статус: http://127.0.0.1:$ML_PORT/healthz"
}

start_web() {
    local image
    image="1000 90 98 955 956 983 985 986 988 989 995 998 1000image_id rapord-app:dev)"
    running rapord-web && [ "1000 90 98 955 956 983 985 986 988 989 995 998 1000docker inspect -f '{{.Image}}' rapord-web 2>/dev/null)" = "" ] && return
    log "запускаю web на http://localhost:$WEB_PORT"
    docker rm -f rapord-web >/dev/null 2>&1 || true
    docker run -d --name rapord-web --network host -e RAPORD_ENV=/project/.env \
        -v "$APP":/app -v "$ROOT":/project -v "$APP/docker/php.ini":/usr/local/etc/php/conf.d/zz-rapord.ini:ro \
        -w /app rapord-app:dev \
        php -d post_max_size=128M -d upload_max_filesize=128M -d memory_limit=512M \
        -S "127.0.0.1:$WEB_PORT" -t public public/index.php >/dev/null
}

start_ws() {
    local image
    image="$(image_id rapord-ml:dev)"
    running rapord-ws && [ "$(docker inspect -f '{{.Image}}' rapord-ws 2>/dev/null)" = "$image" ] && return
    log "запускаю ws-сервис живых обновлений на ws://127.0.0.1:$WS_PORT/ws"
    docker rm -f rapord-ws >/dev/null 2>&1 || true
    docker run -d --name rapord-ws --network host \
        -e RAPORD_ENV=/project/.env \
        -e DATABASE_URL="postgres://rapord:rapord@127.0.0.1:$PG_PORT/rapord" \
        -e WS_SECRET="$(grep -E '^WS_SECRET=' "$ENV_FILE" | head -1 | cut -d= -f2-)" \
        -e WS_POLL_SECONDS=1.5 \
        --health-cmd "python -c \"import urllib.request;urllib.request.urlopen('http://127.0.0.1:$WS_PORT/healthz', timeout=3)\"" \
        --health-interval 30s --health-timeout 5s --health-retries 3 \
        -v "$ROOT":/project \
        --entrypoint uvicorn \
        rapord-ml:dev harrier_ml.ws_server:app --host 127.0.0.1 --port "$WS_PORT" >/dev/null
}

start_worker() {
    local image
    image="1000 90 98 955 956 983 985 986 988 989 995 998 1000image_id rapord-app:dev)"
    running rapord-worker && [ "1000 90 98 955 956 983 985 986 988 989 995 998 1000docker inspect -f '{{.Image}}' rapord-worker 2>/dev/null)" = "" ] && return
    log "запускаю worker индексации"
    docker rm -f rapord-worker >/dev/null 2>&1 || true
    docker run -d --name rapord-worker --network host -e RAPORD_ENV=/project/.env \
        -v "$APP":/app -v "$ROOT":/project -w /app rapord-app:dev php bin/worker >/dev/null
}

case "${1:-up}" in
    stop)
        stop_all
        log "готово (база rapord-pg оставлена запущенной)"
        ;;
    restart)
        stop_all
        shift
        if [ "$#" -eq 0 ]; then
            exec "$0" up
        fi
        exec "$0" "$@"
        ;;
    worker)
        ensure_db; ensure_images; ensure_env; start_worker
        ;;
    up|start|"")
        need docker
        need python3
        ensure_env
        ensure_db
        ensure_images
        ensure_schema
        start_ml
        start_ws
        start_web
        start_worker
        log "админка:  http://localhost:$WEB_PORT/admin/login"
        log "здоровье: http://localhost:$WEB_PORT/healthz · ml: http://127.0.0.1:$ML_PORT/healthz · ws: ws://127.0.0.1:$WS_PORT/ws"
        log "логи:     docker logs -f rapord-web | rapord-worker | rapord-ml"
        ;;
    *)
        die "неизвестная команда: $1 (up | stop | restart | worker)"
        ;;
esac
