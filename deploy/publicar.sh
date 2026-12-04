#!/bin/sh
# Publicação do GO Vision na Hetzner. Executar como root, COM a reserva do
# canal (coord.py claim-publication), em etapas: ./publicar.sh app|v6|nginx|gate|check
# Nada aqui imprime segredos. Backups em /opt/go-vision/backup-<etapa>-<UTC>.
set -eu
REPO=/opt/gonuvem-repo/services/go-vision
V6=/opt/GoIntelligence/dentino_rag_project
CONF=/etc/nginx/sites-available/dentalgo-main-emergency-20261113.conf
TS=$(date -u +%Y%m%dT%H%M%SZ)

wait_http() { # url tentativas
  i=0; while [ $i -lt "$2" ]; do curl -sf -m 5 -o /dev/null "$1" && return 0; i=$((i+1)); sleep 3; done; return 1
}

case "${1:-}" in
app)
  cd "$REPO"
  docker compose -p go-vision -f deploy/compose.yml up -d --no-build web
  wait_http http://127.0.0.1:18095/up 40
  docker exec go-vision-web sh -c 'touch /app/storage/govision.sqlite && php artisan migrate --force --no-interaction'
  docker compose -p go-vision -f deploy/compose.yml up -d --no-build worker
  curl -s -o /dev/null -w 'entrar %{http_code}\n' http://127.0.0.1:18095/future-project/entrar
  ;;
v6)
  B=/opt/go-vision/backup-v6-$TS; mkdir -p "$B"
  cp -a "$V6/main.py" "$B/main.py"; sha256sum "$V6/main.py" > "$B/main.py.sha256"
  [ -e "$V6/dentino/govision_api.py" ] && cp -a "$V6/dentino/govision_api.py" "$B/" || true
  install -m 644 "$REPO/deploy/v6/govision_api.py" "$V6/dentino/govision_api.py"
  grep -q 'dentino.govision_api' "$V6/main.py" || printf '\n# GO Vision: endpoint próprio (POST /govision/evidence), chave exclusiva em arquivo.\nfrom dentino.govision_api import router as govision_router\napp.include_router(govision_router)\n' >> "$V6/main.py"
  install -d -m 700 "$V6/data/govision"
  install -m 600 /opt/go-vision/secrets/v6_key "$V6/data/govision/evidence.key"
  docker exec dentino-api-v4 python -c "import ast; ast.parse(open('/app/main.py').read()); import dentino.govision_api"
  docker restart dentino-api-v4 >/dev/null
  wait_http http://127.0.0.1:8005/health 100
  echo "v6 health ok; rollback: cp $B/main.py $V6/main.py && rm $V6/dentino/govision_api.py && docker restart dentino-api-v4"
  ;;
nginx)
  B=/opt/go-vision/backup-nginx-$TS; mkdir -p "$B"; cp -a "$CONF" "$B/"
  grep -q 'future-project' "$CONF" && { echo "já contém future-project"; exit 0; }
  python3 - "$CONF" "$REPO/deploy/nginx-future-project.conf" <<'PY'
import sys
conf, snip = sys.argv[1], sys.argv[2]
lines = open(conf, encoding="utf-8").read().split("\n")
block = [l for l in open(snip, encoding="utf-8").read().split("\n") if l.strip() and not l.lstrip().startswith("#")]
idx = [i for i, l in enumerate(lines) if l.rstrip() == "    location / {"]
assert len(idx) == 1, "esperava um único 'location / {' (bloco 443)"
lines[idx[0]:idx[0]] = block
open(conf, "w", encoding="utf-8").write("\n".join(lines))
PY
  if nginx -t 2>/dev/null; then systemctl reload nginx; else cp -a "$B/$(basename "$CONF")" "$CONF"; echo "nginx -t falhou; restaurado"; exit 1; fi
  sha256sum "$CONF"
  echo "rollback: cp $B/$(basename "$CONF") $CONF && nginx -t && systemctl reload nginx"
  ;;
gate)
  # Chave nova só se ainda não existir; nunca impressa.
  install -d -m 700 -o 101 -g 101 /opt/go-vision/gate
  if [ ! -s /opt/go-vision/secrets/gate_key ]; then
    (umask 077; python3 -c "import secrets;print(secrets.token_urlsafe(48))" > /opt/go-vision/secrets/gate_key)
  fi
  chown 10001:10001 /opt/go-vision/secrets/gate_key; chmod 600 /opt/go-vision/secrets/gate_key
  (umask 077; printf 'map $http_x_govision_gate $gv_gate_ok { default 0; "%s" 1; }\n' "$(cat /opt/go-vision/secrets/gate_key)" > /opt/go-vision/gate/gate-key.conf)
  chown 101:101 /opt/go-vision/gate/gate-key.conf; chmod 600 /opt/go-vision/gate/gate-key.conf
  cd "$REPO"
  docker compose -p go-vision -f deploy/compose.yml up -d --no-build gate web worker
  sleep 5
  docker exec go-vision-core-gate nginx -t 2>&1 | tail -1
  echo "rollback: docker rm -f go-vision-core-gate (o login volta a 'indisponível'; nada no Core muda)"
  ;;
check)
  for p in /future-project /future-project/ /future-project/entrar /future-project/robots.txt /; do
    curl -s -o /dev/null -w "$p %{http_code} %{redirect_url}\n" --resolve dentalgo.com.br:443:127.0.0.1 "https://dentalgo.com.br$p"
  done
  curl -sI --resolve dentalgo.com.br:443:127.0.0.1 https://dentalgo.com.br/future-project/entrar | grep -i -E 'x-robots|set-cookie: govision' | cut -c1-80
  K=$(cat /opt/go-vision/secrets/v6_key)
  curl -s -o /dev/null -w 'v6 sem chave %{http_code}\n' -X POST http://127.0.0.1:8005/govision/evidence -H 'Content-Type: application/json' -d '{}'
  curl -s -o /dev/null -w 'v6 corpo invalido %{http_code}\n' -X POST http://127.0.0.1:8005/govision/evidence -H "X-GoVision-Key: $K" -H 'Content-Type: application/json' -d '{"topics":[]}'
  unset K
  docker ps --filter name=go-vision --format '{{.Names}} {{.Status}}'
  ;;
*) echo "uso: $0 app|v6|nginx|gate|check"; exit 2;;
esac
