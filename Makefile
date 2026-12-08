# Every command runs in Docker: PHP and Composer are not needed on the host.
# Written for GNU Make 3.81 (macOS default) and newer.

SHELL := /bin/bash
.DEFAULT_GOAL := help

COMPOSE := docker compose
EXEC := $(COMPOSE) exec -T -u sail app
HOST_UID := $(shell id -u)
HOST_GID := $(shell id -g)

.PHONY: help setup env-file bootstrap-vendor up down sh artisan composer migrate fresh test audit lint lint-fix analyse deptrac ide-helper openapi check logs psql tinker test-filter coverage

help: ## List the available targets
	@grep -hE '^[a-zA-Z_-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

setup: env-file bootstrap-vendor ## First run and re-run: .env, dependencies, containers, app key, migrations
	$(COMPOSE) up --build --remove-orphans --wait -d
	$(EXEC) composer install --no-interaction
	@if grep -q '^APP_KEY=$$' .env; then $(EXEC) php artisan key:generate --ansi; fi
	$(EXEC) php artisan migrate --no-interaction
	$(EXEC) php artisan queue:restart

# .env is created once and never overwritten; the container user always matches the host user.
env-file:
	@[ -f .env ] || cp .env.example .env
	@grep -q '^DB_CONNECTION=pgsql' .env || { echo '.env predates the PostgreSQL setup: move it aside (mv .env .env.backup) and run make setup again.' >&2; exit 1; }
	@sed -i.bak -e 's/^WWWUSER=.*/WWWUSER=$(HOST_UID)/' -e 's/^WWWGROUP=.*/WWWGROUP=$(HOST_GID)/' .env && rm -f .env.bak

# The app image is built from vendor/laravel/sail, so a fresh clone needs vendor/ before the first build.
# A throwaway Composer container installs it without running package scripts or plugins.
bootstrap-vendor:
	@[ -f vendor/autoload.php ] && [ -f vendor/laravel/sail/runtimes/8.5/Dockerfile ] || docker run --rm -u "$(HOST_UID):$(HOST_GID)" -e COMPOSER_HOME=/tmp/composer -v "$(CURDIR)":/app -w /app composer:2 install --no-scripts --no-plugins --ignore-platform-reqs --no-interaction

up: ## Start the containers
	$(COMPOSE) up -d --wait

down: ## Stop and remove the containers (volumes are kept)
	$(COMPOSE) down

sh: ## Open a shell in the app container
	$(COMPOSE) exec -u sail app bash

tinker: ## Open Laravel Tinker
	$(COMPOSE) exec -u sail app php artisan tinker

psql: ## Open psql on the development database
	$(COMPOSE) exec pgsql sh -c 'psql -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'

logs: ## Follow the container logs
	$(COMPOSE) logs -f --tail=100

artisan: ## Run an artisan command, e.g. make artisan CMD="route:list"
	$(EXEC) php artisan $(CMD)

composer: ## Run a composer command, e.g. make composer CMD="show"
	$(EXEC) composer $(CMD)

migrate: ## Run the database migrations
	$(EXEC) php artisan migrate --no-interaction

fresh: ## Drop all tables, migrate and seed
	$(EXEC) php artisan migrate:fresh --seed --no-interaction

test: ## Run the test suite
	$(EXEC) php artisan test

test-filter: ## Run matching tests only, e.g. make test-filter name=Delivered
	$(EXEC) php artisan test --filter='$(name)'

coverage: ## Run the test suite with a coverage summary (pcov)
	$(EXEC) php artisan test --coverage

audit: ## Check the locked dependencies for known security advisories
	$(EXEC) composer audit

lint: ## Check code style with Pint (framework files in bootstrap, config, public, routes are excluded)
	$(EXEC) vendor/bin/pint --test

lint-fix: ## Fix code style with Pint
	$(EXEC) vendor/bin/pint

analyse: ## Run static analysis (Larastan, PHPStan level max)
	$(EXEC) vendor/bin/phpstan analyse --no-progress --memory-limit=1G

deptrac: ## Check module boundaries: modules talk to each other only through their Api
	$(EXEC) vendor/bin/deptrac analyse --config-file=deptrac.yaml --no-progress

openapi: ## Write the OpenAPI description to docs/openapi.json (UI at /docs/api while the stack runs)
	$(EXEC) php artisan scramble:export --path=docs/openapi.json

ide-helper: ## Generate IDE helper files (gitignored)
	$(EXEC) php artisan ide-helper:generate
	$(EXEC) php artisan ide-helper:meta
	$(EXEC) php artisan ide-helper:models --nowrite --dir=src

check: lint analyse deptrac test ## Run all quality gates: style, static analysis, module boundaries, tests
