# APIShield dashboard

Next.js 16.5 (App Router, Cache Components) console for the APIShield control plane. All data comes
from the Laravel API through same-origin rewrites (`/api/*`, `/sanctum/*`, ADR-0006); there is no
mock data.

## Commands

| Command | What it does |
|---|---|
| `npm run dev` | Dev server (`PORT=3001 BACKEND_INTERNAL_URL=http://127.0.0.1:8001 npm run dev` when 3000/8000 are taken) |
| `npm run build` / `npm start` | Production build (`output: "standalone"`) |
| `npm run lint` / `npm run typecheck` / `npm test` | ESLint, `next typegen && tsc`, Vitest |
| `npm run api:types` | Regenerate `src/lib/api/schema.d.ts` from `docs/openapi.yaml` |
| `npm run api:check` | Fail if the generated types differ from the contract (CI) |

## Environment

| Variable | Default | Use |
|---|---|---|
| `BACKEND_INTERNAL_URL` | `http://127.0.0.1:8000` | Laravel origin the rewrites point to (baked in at build time) |
| `SESSION_COOKIE_NAME` | `apishield_session` | Session cookie the `proxy` checks before redirecting to `/login` (UX only) |
| `NEXT_PUBLIC_SHOW_DEMO_HINT` | unset | `true` shows the "local demo accounts" note on `/login` |

## Layout

- `src/lib/api/` typed client (`client.ts`: XSRF header, 419 retry, 401 handler; `errors.ts`: error envelope)
- `src/components/shell/` sidebar, topbar, command palette, switchers (adapted from Studio Admin, MIT, see `THIRD_PARTY_NOTICES.md`)
- `src/app/(app)/` authenticated console; `src/app/login`; `src/app/healthz` (liveness, no backend call)
- UI preferences (theme, sidebar state, selected organization/project/environment) live in cookies, never localStorage.
