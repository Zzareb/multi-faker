# Run `make` to list targets. Commands run with the local PHP by default;
# use `make <target> PHP="docker compose exec php php"` to run them in the container.
PHP      ?= php
COMPOSER ?= composer
CONSOLE   = $(PHP) bin/console
DC        = docker compose
TARGET   ?= local

.DEFAULT_GOAL := help
.PHONY: help install up down demo-up demo-down validate plan demo-dry demo-load load-test test test-db phpstan cs cs-fix rector qa docs-md

help: ## List targets
	@grep -hE '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

## —— Setup ———————————————————————————————————————————————————————————————
install: ## Install PHP dependencies
	$(COMPOSER) install

up: ## Start the tool (web UI on http://localhost:8080, worker, database)
	$(DC) up -d --build --wait

down: ## Stop every container
	$(DC) --profile demo down

demo-up: ## Start the demo information system (CRM Postgres, billing MySQL, Keycloak)
	$(DC) --profile demo up -d --wait crm-db billing-db keycloak

demo-down: ## Stop the demo information system and drop its data
	$(DC) --profile demo rm -sfv crm-db billing-db keycloak

## —— Fixtures ————————————————————————————————————————————————————————————
validate: ## Validate the whole workspace
	$(CONSOLE) multi-faker:validate -t $(TARGET)

plan: ## Show the load order of a scenario: make plan SCENARIO=demo
	$(CONSOLE) multi-faker:plan $(or $(SCENARIO),demo) -t $(TARGET)

demo-dry: ## Evaluate the demo scenario without writing anything
	$(CONSOLE) multi-faker:load demo -t $(TARGET) --dry-run --dump

demo-load: ## Load the demo scenario into the demo stack
	$(CONSOLE) multi-faker:load demo -t $(TARGET)

load-test: ## Load 100k customers + 100k accounts into the demo databases
	$(CONSOLE) multi-faker:load load-test -t $(TARGET) --no-debug

## —— Quality —————————————————————————————————————————————————————————————
test: ## Run the test suite
	$(PHP) vendor/bin/phpunit

test-db: ## Also run the DBAL tests against the demo databases (make demo-up first)
	TEST_PGSQL_URL='postgresql://crm:crm@127.0.0.1:5433/crm?serverVersion=16' \
	TEST_MYSQL_URL='mysql://billing:billing@127.0.0.1:3307/billing?serverVersion=8.4' \
	$(PHP) vendor/bin/phpunit tests/Integration/DbalPlatformsTest.php

phpstan: ## Static analysis (level max)
	$(CONSOLE) cache:warmup --env=dev -q
	$(PHP) -d memory_limit=1G vendor/bin/phpstan analyse

cs: ## Check coding standards
	$(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix coding standards
	$(PHP) vendor/bin/php-cs-fixer fix

rector: ## Preview automated refactorings
	$(PHP) -d memory_limit=1G vendor/bin/rector process --dry-run

qa: cs phpstan rector test ## Everything CI runs

docs-md: ## Write the Markdown copies of the HTML pages in docs/artifacts
	for page in docs/artifacts/*/index.html; do bin/html2md.py "$$page" "$${page%index.html}README.md"; done
