#!/bin/sh
# Restauration d'une sauvegarde : ./docker/restore.sh backups/onefact-AAAAMMJJ-HHMMSS.sql.gz
# Arrête l'application, recrée une base vide, restaure, puis redémarre.
set -eu
f=${1:?usage: docker/restore.sh <fichier.sql.gz>}
[ -f "$f" ] || { echo "Fichier introuvable : $f" >&2; exit 1; }
ENVF=${ENV_FILE:-.env.docker}
dc="docker compose --env-file $ENVF"
printf "Cette opération REMPLACE toute la base actuelle par %s. Continuer ? [oui/N] " "$f"
read -r a; [ "$a" = "oui" ] || { echo "Abandon."; exit 1; }
$dc stop web app scheduler
$dc exec -T db sh -c 'dropdb -U "$POSTGRES_USER" --if-exists "$POSTGRES_DB" && createdb -U "$POSTGRES_USER" "$POSTGRES_DB"'
gunzip -c "$f" | $dc exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q'
$dc up -d
echo "Restauration terminée."
