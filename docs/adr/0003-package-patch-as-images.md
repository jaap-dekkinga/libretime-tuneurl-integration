# ADR-0003: Ship the LibreTime patch as custom images and a migration

- **Status:** Proposed
- **Date:** 2026-12-10
- **Deciders:** to be confirmed

## Context

`docker-compose.yml` runs stock `ghcr.io/libretime/*` images. The TuneURL changes are copied into running containers with `docker cp`, and the `tuneurl_id` column is added with a manual `ALTER TABLE`. Recreating a container removes the feature without warning, and production has already drifted from this repo (known issues KI-3, KI-4).

## Options considered

1. **Keep `docker cp`**, wrapped in a script. Quick, still lost on recreate, still no single source of truth.
2. **Custom images** for `legacy` and `analyzer` built from this repo (the repo already has a multi-stage `Dockerfile` and `docker-bake.json` from upstream), published to GHCR, referenced in `docker-compose.yml`; add a Django migration for `tuneurl_id`.
3. **Upstream the feature** to LibreTime as a generic "playlist item metadata / external interaction" plugin hook.

## Decision

Option 2 now, with option 3 as a long-term aim. Custom images make deployment repeatable and versioned; a migration makes the schema change part of `libretime-api migrate`.

## Consequences

- Positive: reproducible deploys, rollback by image tag, CI can test the patch.
- Negative: we own image builds and must rebase on each LibreTime release.
- Follow-up: keep the TuneURL diff small and isolated (one JS module, one PHP service class) to make rebases and a later upstream proposal easy; remove vendored `.m2`, `node_modules` and binaries from git (KI-8).
