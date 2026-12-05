# APIShield developer commands.
# Only targets that work today are defined. Container targets (up, down, seed,
# logs, demo, e2e, benchmark) are added in Phase 1+ once Docker/OrbStack is
# installed and they can be verified (see docs/LOCAL_STARTUP.md).

BACKEND := apps/backend
DASHBOARD := apps/dashboard

.PHONY: help setup lint typecheck test build check

help: ## List available targets
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

setup: ## Install backend and dashboard dependencies from lockfiles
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
