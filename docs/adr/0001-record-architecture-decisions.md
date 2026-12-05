# ADR-0001: Record architecture decisions

- Status: Accepted
- Date: 2026-12-05

## Context
APIShield is built by several specialist agents working in parallel (PRD §0). Decisions that
cross agent boundaries (contracts, runtime, security model) must be visible, reviewable and
traceable, and the PRD requires `docs/adr/` to be maintained.

## Decision
- Use short MADR-style ADRs in `docs/adr/NNNN-kebab-title.md` with the sections Title, Status,
  Date, Context, Decision, Consequences, Alternatives considered.
- Statuses: **Proposed** (needs a spike or owner approval), **Accepted** (owner-approved),
  **Superseded by ADR-NNNN**, **Rejected**.
- An ADR that depends on behaviour not yet proven locally says so explicitly and names the
  phase/spike that will prove it. Unverified details are labelled "to verify".
- Accepted ADRs are not rewritten; a change in direction is a new ADR that supersedes the old one.
- `docs/adr/README.md` is the index and must list every ADR with its current status.
- The architect/lead owns `docs/adr/**`; other agents propose changes through the lead.

## Consequences
- Every phase report can reference decisions by number.
- Small overhead per decision; kept low by the < 80-line guideline.

## Alternatives considered
- Decisions only in `docs/PROGRESS.md`: loses rationale and alternatives.
- Full MADR template: more ceremony than a solo/portfolio project needs.
