# ADR-0004: PHP runtime — FrankenPHP 1.14.1, classic mode

- Status: Accepted (owner, 2026-12-05)
- Date: 2026-12-05

## Context
PRD §2 asks to pick PHP-FPM or FrankenPHP and explain; Octane is optional after profiling.

## Decision
- Image `dunglas/frankenphp:1.14.1-php8.4-trixie` (pinned in `docs/VERSIONS.md`), PHP 8.4.
- Run FrankenPHP in **classic (non-worker) mode**: one request, one fresh PHP bootstrap, same
  semantics as PHP-FPM. No Nginx + FPM pair needed; one container serves HTTP.
- The same image runs the queue worker (Horizon) and scheduler as separate Compose services
  with different commands.
- Worker mode / Laravel Octane is considered only after Phase 5 profiling shows request
  bootstrap is a measured bottleneck, and requires an audit for state leaking between requests
  (tenant context, auth guards, singletons).

## Consequences
- Simpler container topology than Nginx + PHP-FPM.
- No cross-request state bugs while tenancy and auth are being built.
- Performance numbers from classic mode must not be presented as Octane numbers.

## Alternatives considered
- PHP-FPM + Nginx: proven, but two processes/containers and more config for no gain locally.
- FrankenPHP worker mode / Octane now: premature; adds state-leak risk before profiling exists.
