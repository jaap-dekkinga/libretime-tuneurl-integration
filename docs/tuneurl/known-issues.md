# Known issues and constraints

Ordered by impact. Each item says what you see, the cause as far as we can tell from the code, and what to do. "Confirmed" means verified in code or by a user report; "Hypothesis" means it still needs checking with TuneURL.

## KI-1: "Max number of TuneURL have been created, contact the service desk for questions"

**Severity:** blocker. No new interactions can be created.

**What you see.** In the playlist editor, *Adding interaction* (Website `www.klaxon.ai`, Pop-up Message `Go to website`, Fingerprint Version `V1`) fails on **Submit** with the red message above. Reported 10 December 2026.

**Cause.**

- Confirmed: the message is not in this repo. It is returned by the TuneURL cloud endpoint `POST /dev/create-tuneurl` and shown by the dialog's error handler.
- Confirmed: every request sends the same hard-coded account id `uid` (in `legacy/public/js/airtime/dashboard/dashboard.js`), so all stations, environments and test runs share one quota.
- Hypothesis: the cloud counts records per `uid` and the cap is now reached. Orphaned records add to the count, because:
  - removing a playlist, or deleting a track, never calls `delete-tuneurl`; only clicking ✕ on the Trigger-Audio row does;
  - `delete-tuneurl` is fire-and-forget, so a failed delete is never retried or reported;
  - each submit uses a new name (`<playlist>-<timestamp>`), so retries after a timeout create duplicates.

**Workaround.**

1. Ask the TuneURL service desk for the current count and limit on the account, and for a cleanup of test records or a higher limit.
2. Delete unused interactions: remove their Trigger-Audio rows from playlists while online, which calls `delete-tuneurl`.
3. Avoid creating interactions in test or demo environments with the production `uid`.

**Status (December 2026).** Quota raised by the account owner (`max_tuneurls`), and partly fixed in code. The cloud calls now run on the server and the cloud record is deleted whenever its last playlist row is removed: ✕ on the row, clearing or deleting the playlist, or deleting the trigger file. Failed deletes are logged. A quota error now says that retrying will not help. Still open: records orphaned before this change, retries for failed deletes, and duplicates from retried submits.

**Fix.** Server-side gateway with per-station credentials, a quota check before upload and a reconciliation job. See [ADR-0002](../adr/0002-server-side-tuneurl-gateway.md). Until then, improve the dialog: show the quota error as a clear, non-retryable state and point to the service desk.

**Open questions for TuneURL:** limit per `uid`; whether delete frees quota; whether a list endpoint exists; whether each station can get its own `uid` or API key.

## KI-2: Shared account id and generated secrets are committed to a public repository

**Severity:** high (security).

- The TuneURL `uid` is in browser JavaScript and in this public repo. Anyone can create or delete TuneURLs on that account, which also burns quota (KI-1).
- `config.yml` and `.env.dev` with generated LibreTime passwords (Postgres, RabbitMQ, Icecast) are tracked in git.

**Status (December 2026).** Fixed in the working tree, not in history.

- `config.yml` is no longer tracked and is in `.gitignore`, together with `.env`. Generate it from `config.template.yml` with the values in `.env` (see `.env.example` and the [deployment guide](deployment.md)). `.env.dev` only holds file paths and stays.
- The `uid` and API URL moved to the `tuneurl` section of `config.yml` and are used only by the server (`legacy/application/common/TuneUrl.php`).

**Still required on live systems.** The old values are in git history and this repository is public. Change the Postgres, RabbitMQ and Icecast passwords on every host that used the committed `config.yml`, and ask TuneURL for a new `uid` (or per-station credentials) and revoke the old one. Removing them from history needs a history rewrite and force-push, which has not been done.

## KI-3: Deployed UI and repository have drifted

**Severity:** medium.

The dialog in production shows a **Fingerprint Version** dropdown (V1). The code here has only Website and Pop-up Message and does not send a fingerprint version. The deployed build therefore comes from somewhere else, or from uncommitted edits made on the host.

**Action.** Find the deployed files (`docker exec` into `legacy`, diff against this repo), commit them, and make this repo the single source of truth.

## KI-4: Patch is applied with `docker cp` into stock images

**Severity:** medium.

`docker-compose.yml` uses upstream `ghcr.io/libretime/*` images. The TuneURL changes are copied into running containers by hand (see [deployment.md](deployment.md)). Recreating a container (`docker-compose up` after an image update, host reboot with `--force-recreate`, LibreTime upgrade) silently removes the feature. The `tuneurl_id` column is added with a manual `ALTER TABLE` and is not part of a migration.

**Action.** Build custom images from this repo and add a migration. See [ADR-0003](../adr/0003-package-patch-as-images.md).

## KI-5: Fragile UI coupling

**Severity:** medium.

- The trigger clip is found by searching library table rows for the text `Trigger-Audio`; the code falls back to library id `au_1`. Renaming the file or a different upload order breaks it.
- The TuneURL id for delete is parsed from the visible track title (`Trigger-Audio_<id>`).
- Library rows named `Trigger-Audio` are hidden with timeouts (1–1.3 s), which is racy.
- The interaction is bound to seconds 0–5 of the file, ignoring cue-in, so a track with a cue-in point registers audio that never airs.

## KI-6: Hard-coded environment values

**Severity:** low to medium.

Cloud base URL, `triggerSoundId=7`, `type=open_page`, demo hostnames (EC2, `tuneurl-demo.com`), certificate paths and the POC server's `base_host_url` are in code. A second station needs code edits.

## KI-7: Destructive analyzer path

**Severity:** low (not wired to the UI).

`PUT /rest/media/{id}` with `isConcat` makes the analyzer run `ffmpeg -i concat:trigger|track -c copy track -y`, overwriting the original track in place. `concat:` with `-c copy` only works reliably for MP3 files with matching parameters. Keep it disabled or remove it.

## KI-8: Large vendored artefacts in git

**Severity:** low.

`tuneurl/.m2` (~14 MB Maven cache), `node_modules/`, compiled `fingerprintexec` binaries and sample audio are tracked. They slow clones and hide real changes in diffs.
