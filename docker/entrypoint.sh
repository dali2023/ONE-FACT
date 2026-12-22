#!/bin/sh
# Point d'entrée : attend la base, prépare le schéma (une seule instance « app » le fait), puis lance la commande.
set -eu
cd /app

if [ -z "${APP_SECRET:-}" ] || [ "$APP_SECRET" = "change-me" ]; then
    echo "APP_SECRET manquant : définissez une valeur aléatoire (openssl rand -hex 32)." >&2
    exit 1
fi

wait_db() {
    i=0
    until php bin/console dbal:run-sql "SELECT 1" >/dev/null 2>&1; do
        i=$((i + 1))
        [ "$i" -ge 60 ] && { echo "Base de données injoignable après 60 tentatives." >&2; exit 1; }
        sleep 2
    done
}

if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    wait_db
    case "${DATABASE_URL:-}" in
        postgres*)
            # Les migrations versionnées ciblent SQLite : sur PostgreSQL le schéma est créé/synchronisé depuis les entités.
            php bin/console doctrine:schema:update --force --no-interaction
            ;;
        *)
            php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
            ;;
    esac
    if [ "${SEED_DEMO:-0}" = "1" ] && ! php bin/console dbal:run-sql "SELECT id FROM company LIMIT 1" 2>/dev/null | grep -Eq '^ +[0-9]+ *$'; then
        echo "Première installation : chargement du jeu de démonstration (changez les mots de passe !)."
        php bin/console app:seed-demo --no-interaction
    fi
    chown -R www-data:www-data var public/uploads 2>/dev/null || true
fi

exec "$@"
