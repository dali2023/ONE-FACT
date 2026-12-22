#!/bin/sh
# Contrôle de bout en bout après démarrage : santé, page de connexion, en-têtes de sécurité, PDF non accessible sans session.
set -eu
base=${1:-http://localhost:${HTTP_PORT:-8080}}
ok=0; ko=0
check() { if [ "$2" = "$3" ]; then echo "OK    $1"; ok=$((ok+1)); else echo "ECHEC $1 (obtenu: $2, attendu: $3)"; ko=$((ko+1)); fi; }
i=0; until [ "$(curl -s -o /dev/null -w '%{http_code}' "$base/healthz")" = "200" ]; do i=$((i+1)); [ $i -ge 30 ] && break; sleep 3; done
check "healthz" "$(curl -s -o /dev/null -w '%{http_code}' "$base/healthz")" 200
check "page de connexion" "$(curl -s -o /dev/null -w '%{http_code}' "$base/login")" 200
check "accueil protégé (redirection)" "$(curl -s -o /dev/null -w '%{http_code}' "$base/")" 302
check "relevé protégé (redirection)" "$(curl -s -o /dev/null -w '%{http_code}' "$base/tiers/1/releve")" 302
check "fichier .php direct refusé" "$(curl -s -o /dev/null -w '%{http_code}' "$base/index.php/../../etc/passwd")" 404
check "nosniff" "$(curl -sI "$base/login" | tr -d '\r' | grep -ci '^x-content-type-options: nosniff')" 1
echo "$ok réussi(s), $ko échec(s)"; [ $ko -eq 0 ]
