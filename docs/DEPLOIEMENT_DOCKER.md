# Déploiement Docker de ONE FACT

Architecture (`compose.yaml`) :

| Service | Image | Rôle |
|---|---|---|
| `db` | `postgres:16-alpine` | Base PostgreSQL 16 (volume `db_data`) |
| `app` | build `--target app` (PHP 8.4-FPM) | Application Symfony ; **seule** instance qui prépare le schéma au démarrage |
| `web` | build `--target web` (nginx) | Fichiers statiques + FastCGI vers `app` ; seul port exposé (`HTTP_PORT`, 8080) |
| `scheduler` | même image que `app` | File de tâches (chaque minute), relances et notifications (chaque heure), facturation automatique, contrats et contrôle du journal d’audit (chaque jour) |
| `backup` | `postgres:16-alpine` | *Optionnel* (`--profile backup`) : `pg_dump` quotidien compressé dans `./backups`, rotation `BACKUP_KEEP_DAYS` |

Volumes : `db_data` (données), `app_var` (imports, preuves de livraison, journaux, partage), `app_uploads` (logos, partagé en lecture seule avec nginx).

## Premier démarrage

```bash
cp .env.docker.example .env.docker
# renseigner APP_SECRET (openssl rand -hex 32), POSTGRES_PASSWORD, PUBLIC_URL
docker compose --env-file .env.docker up -d --build
docker compose --env-file .env.docker ps          # tous les services doivent passer « healthy »
curl http://localhost:8080/healthz
```

* `SEED_DEMO=1` (première installation uniquement, base vide) charge le jeu de démonstration : comptes `admin@onefact.app` (mot de passe `Admin123!`) et autres — **à changer immédiatement**, ne jamais l’activer en production réelle.
* Placer un proxy TLS devant le port 8080 (Traefik, Caddy, nginx…). `TRUSTED_PROXIES=private_ranges` est déjà défini : les liens, e-mails et PDF utilisent le bon schéma `https`.

## Mise à jour

```bash
git pull
docker compose --env-file .env.docker up -d --build
```

Au redémarrage, `app` synchronise le schéma (`doctrine:schema:update --force`, opérations additives). Les migrations versionnées du dépôt ciblent SQLite ; sur PostgreSQL le schéma est déduit des entités (chemin validé par la suite de tests, exécutée sur PostgreSQL 16).
**Sauvegardez avant toute mise à jour** (`docker compose --profile backup up -d`, ou `docker compose exec db pg_dump -U onefact onefact | gzip > sauvegarde.sql.gz`).

## Restauration

```bash
gunzip -c backups/onefact-AAAAMMJJ-HHMM.sql.gz | docker compose exec -T db psql -U onefact onefact
```

## Exploitation

| Besoin | Commande |
|---|---|
| Journaux | `docker compose logs -f app web scheduler` |
| Console Symfony | `docker compose exec app php bin/console <commande>` |
| Vérifier le journal d’audit | `docker compose exec app php bin/console app:audit:verify` |
| Lancer un traitement planifié à la main | `docker compose exec app php bin/console app:reminders:send` |
| Arrêt sans perte de données | `docker compose down` (ajouter `-v` **supprime** les volumes : ne jamais le faire en production) |

## Variables

`APP_SECRET`, `POSTGRES_PASSWORD` (obligatoires — le démarrage échoue sans elles), `POSTGRES_USER`, `POSTGRES_DB`, `PUBLIC_URL`, `HTTP_PORT`, `TZ`, `APP_NAME`, `APP_CURRENCY`, `SEED_DEMO`, `BACKUP_KEEP_DAYS`. La configuration e-mail (SMTP), WhatsApp et webhooks se règle dans l’application (Administration).

## Sécurité

* Aucun secret dans l’image ni dans le dépôt (`.env.docker` est ignoré par Git et par Docker).
* Seul nginx est exposé ; la base n’est joignable que sur le réseau interne Compose.
* Sessions et cookies : `secure`, `httponly`, `SameSite=Lax` (le service doit donc être servi en HTTPS).
