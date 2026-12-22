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
make init                      # crée .env.docker avec APP_SECRET et POSTGRES_PASSWORD aléatoires
$EDITOR .env.docker            # renseigner PUBLIC_URL (et SEED_DEMO si démonstration)
make up                        # construit et démarre
make ps                        # tous les services doivent passer « healthy »
make smoke                     # contrôles de bout en bout (santé, connexion, protections, en-têtes)
```

Sans `make` : `cp .env.docker.example .env.docker`, renseigner les secrets (`openssl rand -hex 32`), puis `docker compose --env-file .env.docker up -d --build`.

* `SEED_DEMO=1` (première installation uniquement, base vide) charge le jeu de démonstration : comptes `admin@onefact.app` (mot de passe `Admin123!`) et autres — **à changer immédiatement**, ne jamais l’activer en production réelle.
* Placer un proxy TLS devant le port 8080 (Traefik, Caddy, nginx…). `TRUSTED_PROXIES=private_ranges` est déjà défini : les liens, e-mails et PDF (relevés, factures) utilisent le bon schéma `https`.

## Mise à jour

```bash
make update      # sauvegarde la base, git pull, reconstruit, relance, puis exécute make smoke
```

Au redémarrage, `app` synchronise le schéma (`doctrine:schema:update --force`, opérations additives : nouvelles tables et colonnes — par exemple le journal des mouvements des factures fournisseur et les avoirs fournisseur). Les migrations versionnées du dépôt ciblent SQLite ; sur PostgreSQL le schéma est déduit des entités (chemin validé par la suite de tests, exécutée sur PostgreSQL 16).
Les règlements fournisseurs saisis avant l’introduction du journal restent cohérents : le relevé les affiche sur une ligne « Règlements antérieurs (non détaillés) ».

## Sauvegarde et restauration

| Besoin | Commande |
|---|---|
| Sauvegarde ponctuelle (dans `./backups`) | `make backup` |
| Sauvegarde automatique quotidienne | `docker compose --env-file .env.docker --profile backup up -d` (rotation `BACKUP_KEEP_DAYS`, 14 par défaut) |
| Restauration | `make restore F=backups/onefact-AAAAMMJJ-HHMMSS.sql.gz` (demande confirmation, arrête l’application, remplace la base, redémarre) |
| Fichiers (logos, pièces) | volumes `app_uploads` et `app_var` : `docker run --rm -v onefact_app_uploads:/d -v $PWD/backups:/b alpine tar czf /b/uploads.tgz -C /d .` |

Copier régulièrement `./backups` hors du serveur (stockage objet, autre machine) : une sauvegarde sur le même disque ne protège pas d’une panne du disque.

## Exploitation

| Besoin | Commande |
|---|---|
| Journaux | `make logs` |
| Console Symfony | `make console C="app:audit:verify"` (ou `docker compose exec app php bin/console …`) |
| Shell dans l’application | `make shell` |
| Lancer un traitement planifié à la main | `make console C="app:reminders:send"` |
| Arrêt sans perte de données | `make down` (`docker compose down -v` **supprime** les volumes : ne jamais le faire en production) |

Le planificateur lance seul : la file de tâches (chaque minute), les notifications et relances e-mail (chaque heure), la facturation automatique, les contrats périodiques et la vérification de la chaîne d’empreintes du journal d’audit (chaque jour après 5 h).

## Variables

`APP_SECRET`, `POSTGRES_PASSWORD` (obligatoires — le démarrage échoue sans elles), `POSTGRES_USER`, `POSTGRES_DB`, `PUBLIC_URL`, `HTTP_PORT`, `TZ`, `APP_NAME`, `APP_CURRENCY`, `SEED_DEMO`, `BACKUP_KEEP_DAYS`. La configuration e-mail (SMTP), WhatsApp et webhooks se règle dans l’application (Administration).

## Sécurité

* Aucun secret dans l’image ni dans le dépôt (`.env.docker` est ignoré par Git et par Docker).
* Seul nginx est exposé ; la base n’est joignable que sur le réseau interne Compose.
* Sessions et cookies : `secure`, `httponly`, `SameSite=Lax` (le service doit donc être servi en HTTPS).
