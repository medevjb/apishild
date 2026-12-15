# ADR-0013: License for owned code — Apache-2.0

- Status: **Accepted** (owner, 2026-12-06). `LICENSE` (Apache-2.0 text from apache.org) and `NOTICE` added at the root in Phase 5.
- Date: 2026-12-05

## Context
PRD §13 proposes Apache-2.0 for owned code and requires verifying third-party licenses.
"APIShield" is a working codename; no trademark availability is assumed (PRD §1).

## Decision
- License all code owned by this repository under Apache-2.0 (`LICENSE` at the root, added by the
  lead once approved; SPDX identifier `Apache-2.0`).
- Third-party dependencies keep their own licenses. Before Phase 5 release, produce a dependency
  license inventory (Composer, npm, Go modules, container images) and flag copyleft or unknown
  licenses for owner review.
- Design assets or components from the owner-provided dashboard reference are used only if their
  license permits redistribution; recorded in `docs/design/`.

## Consequences
- Apache-2.0 includes an explicit patent grant and requires preserving NOTICE files of
  Apache-licensed dependencies.
- `docs/openapi.yaml` declares `Apache-2.0` in `info.license`; changes if the owner picks otherwise.

## Alternatives considered
- MIT: simpler, no patent grant.
- AGPL-3.0: discourages hosted forks; unusual for a portfolio project meant to be reused.
