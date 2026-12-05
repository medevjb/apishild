# APIShield — working notes for Claude Code

Read before changing anything:
1. Specification and execution contract: [docs/APIShield-CLAUDE-PRD.md](docs/APIShield-CLAUDE-PRD.md)
2. Current phase, evidence and next steps: [docs/PROGRESS.md](docs/PROGRESS.md)
3. Decisions: [docs/adr/](docs/adr/README.md) · Version pins: [docs/VERSIONS.md](docs/VERSIONS.md) · MVP scope: [docs/MVP_SCOPE.md](docs/MVP_SCOPE.md)

## Rules that override defaults
- Work one phase at a time; stop at each phase gate with evidence and wait for the owner.
- Never mark a task done without a test or command that proves it. No fake data, placeholder endpoints, disabled tests or invented numbers.
- Runtime is Docker Compose on OrbStack (ADR-0003). Laravel Herd is not this project's runtime; host PHP/Node are only for tooling.
- Contracts first: `docs/openapi.yaml` and `docs/API.md` are owned by the lead; change them before dependent code.
- Git: Conventional Commits (`feat(backend): …`, `fix(dashboard): …`, `ci: …`, `docs: …`). Commit and push to `origin` (github.com/medevjb/apishild) after each functional task, once its checks pass locally. Never commit `.env`, keys, certificates or traffic captures.
- No cloud deployment. `.github/workflows/deploy-ssh.yml` exists but is intentionally not wired up.

## Commands (run from the app directory)
| App | Lint | Static / types | Tests | Build |
|---|---|---|---|---|
| apps/backend | `composer lint` | `composer analyse` | `vendor/bin/pest` | — |
| apps/dashboard | `npm run lint` | `npm run typecheck` | `npm test` | `npm run build` |

CI (`.github/workflows/ci.yml`) runs all of these as parallel jobs; `ci-success` is the single gate.
