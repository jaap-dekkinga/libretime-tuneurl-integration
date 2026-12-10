# ADR-0002: Call the TuneURL cloud from a server-side gateway

- **Status:** Proposed. Interim step implemented in December 2026: the legacy PHP app proxies create and delete with the `uid` from `config.yml` (`legacy/application/common/TuneUrl.php`). The Django gateway, quota reporting and reconciliation are still to do.
- **Date:** 2026-12-10
- **Deciders:** to be confirmed (product owner + TuneURL)

## Context

The operator's browser calls `create-tuneurl` and `delete-tuneurl` directly, with a shared account `uid` hard-coded in public JavaScript. Results:

- the account quota is shared by every station and test, and is exhausted ("Max number of TuneURL have been created", known issue KI-1);
- anyone who reads the JS can create or delete records on the account (KI-2);
- there is no server-side log, retry or reconciliation, so orphaned records accumulate;
- configuration (URL, trigger id, type) is hard-coded.

## Options considered

1. **Keep browser-side calls** and move `uid` to a LibreTime setting injected into the page. Cheap, but the credential is still exposed and nothing is logged or reconciled.
2. **Server-side gateway inside LibreTime**: a new endpoint in the Django `api` (or the legacy PHP app) that receives the 5 s clip, holds per-station credentials from `config.yml`, calls the cloud, stores the result, and exposes create / delete / list / quota.
3. **Separate microservice** next to LibreTime (own container), called by the UI and by a worker for reconciliation.

## Decision

Option 2, implemented in the Django `api` service as a small `tuneurl` app, with a Celery task in `worker` for reconciliation. It keeps the credential on the server, reuses LibreTime's auth, DB and config, and avoids a new deployable. Move to option 3 only if several non-LibreTime clients need the same gateway.

Interface sketch:

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/api/v2/tuneurl/interactions` | `{playlist_item_id, website, message, type, fingerprint_version}`; server trims audio from cue-in, calls cloud, stores id |
| DELETE | `/api/v2/tuneurl/interactions/{id}` | Delete in cloud, then remove trigger row; retry on failure |
| GET | `/api/v2/tuneurl/quota` | Used and limit, shown in the dialog before submit |

## Consequences

- Positive: credential not exposed; per-station `uid`; one place for logging, retries and quota errors; server can trim audio from the real cue-in point.
- Negative: more server code to maintain on top of upstream LibreTime; audio processing moves to the server (ffmpeg is already available).
- Risks: depends on TuneURL issuing per-station credentials and a list or quota endpoint. If those do not exist, keep a local ledger of created ids as the source for reconciliation.
