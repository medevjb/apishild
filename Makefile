# APIShield developer commands.
# Container targets need Docker Compose (OrbStack on macOS, docs/LOCAL_STARTUP.md).
# `down` never removes volumes; there is deliberately no target that resets data.

BACKEND := apps/backend
DASHBOARD := apps/dashboard

.PHONY: help setup secrets lint typecheck test build check up down ps logs seed demo bench e2e

help: ## List available targets
	@grep -E '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

secrets: ## Create .env and Redis ACL with generated local secrets (idempotent)
	./scripts/setup-secrets.sh

setup: secrets ## Generate secrets and install backend and dashboard dependencies
	cd $(BACKEND) && composer install --no-interaction
	cd $(BACKEND) && test -f .env || (cp .env.example .env && php artisan key:generate)
	cd $(DASHBOARD) && npm ci --no-audit --no-fund

lint: ## Pint + ESLint
	cd $(BACKEND) && composer lint
	cd $(DASHBOARD) && npm run lint

typecheck: ## Larastan + TypeScript
	cd $(BACKEND) && composer analyse
	cd $(DASHBOARD) && npm run typecheck

test: ## Pest + Vitest
	cd $(BACKEND) && vendor/bin/pest
	cd $(DASHBOARD) && npm test

build: ## Next.js production build
	cd $(DASHBOARD) && npm run build

check: lint typecheck test build ## Everything CI runs, locally

COMPOSE := docker compose

up: secrets ## Build and start the stack, wait until every service is healthy
	$(COMPOSE) up -d --build --wait

down: ## Stop the stack (keeps volumes and data)
	$(COMPOSE) down

ps: ## Show service status and health
	$(COMPOSE) ps

logs: ## Follow logs of all services
	$(COMPOSE) logs -f --tail=100

seed: ## Seed the two demo tenants (refuses to run in production)
	$(COMPOSE) exec backend php artisan db:seed --force

demo: ## Send real demo traffic through the gateway (needs a published dev config)
	./scripts/demo-traffic.sh

bench: ## k6 gateway benchmark against the running, seeded stack (about 9 min)
	./scripts/benchmark.sh

e2e: ## Playwright end-to-end tests against the running stack
	cd tests/e2e && npm ci --no-audit --no-fund && npx playwright test
