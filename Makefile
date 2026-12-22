# Raccourcis d'exploitation Docker — `make help`
ENV ?= .env.docker
DC  := docker compose --env-file $(ENV)

.PHONY: help init up down logs ps update backup restore smoke shell console
help: ## Liste des commandes
	@grep -E '^[a-z]+:.*##' $(MAKEFILE_LIST) | sed 's/:.*## /\t/'
init: ## Crée .env.docker avec des secrets aléatoires
	@test -f $(ENV) && echo "$(ENV) existe déjà" || { cp .env.docker.example $(ENV); \
	sed -i "s/^APP_SECRET=.*/APP_SECRET=$$(openssl rand -hex 32)/; s/^POSTGRES_PASSWORD=.*/POSTGRES_PASSWORD=$$(openssl rand -hex 16)/" $(ENV); \
	echo "$(ENV) créé : renseigner PUBLIC_URL puis make up"; }
up: ## Construit et démarre la pile
	$(DC) up -d --build
down: ## Arrête la pile (les volumes sont conservés)
	$(DC) down
logs: ## Journaux en continu
	$(DC) logs -f --tail=100 app web scheduler
ps: ## État des services
	$(DC) ps
update: backup ## Sauvegarde puis met à jour (git pull + rebuild)
	git pull --ff-only
	$(DC) up -d --build
	./docker/smoke.sh
backup: ## Sauvegarde ponctuelle de la base dans ./backups
	@mkdir -p backups
	$(DC) --profile backup run --rm -T -e BACKUP_LOOP=0 backup
restore: ## Restaure : make restore F=backups/onefact-....sql.gz
	ENV_FILE=$(ENV) ./docker/restore.sh $(F)
smoke: ## Contrôles de bout en bout
	./docker/smoke.sh
shell: ## Shell dans le conteneur applicatif
	$(DC) exec app sh
console: ## Console Symfony : make console C="app:audit:verify"
	$(DC) exec app php bin/console $(C)
