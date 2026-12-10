# CLAUDE.md

Context for AI coding agents and new developers working in this repository. Read [ARCHITECTURE.md](ARCHITECTURE.md) for the full picture and [docs/tuneurl/known-issues.md](docs/tuneurl/known-issues.md) before changing TuneURL code.

## What this repo is

A fork of LibreTime 4.x with a TuneURL integration bolted on, plus a separate TuneURL fingerprint proof-of-concept server. Two products share one repo:

1. **LibreTime + TuneURL patch** (PHP, Python, JS). This is the product.
2. **TuneURL fingerprint POC** (`src/`, `jni/`, `db/`, `setup-builder/`, `build.sh`, `run.sh`, `kill.sh`). Java 8 / Spring Boot 2.7 + C++. Research code for trigger detection; LibreTime does not depend on it.

## Where the TuneURL code is

| Concern | File |
| --- | --- |
| TuneURL button and *Adding interaction* dialog markup | `legacy/application/views/scripts/playlist/playlist.phtml` |
| Dialog logic, 5 s audio trim | `legacy/public/js/airtime/dashboard/dashboard.js` (search `#idForm`, `extractAudioSegment`) |
| Server-side cloud client (create, delete, cleanup of unreferenced ids) | `legacy/application/common/TuneUrl.php`; endpoint `PlaylistController::createTuneurlAction`; config `tuneurl.uid` / `tuneurl.api_url` in `conf.php` |
| Add trigger item with `tuneurlId` | `legacy/public/js/airtime/library/spl.js` (`fnAddItems`) |
| Persist `tuneurl_id` | `legacy/application/controllers/PlaylistController.php` (`addItemsAction`), `legacy/application/models/Playlist.php` (`addAudioClips`, `buildEntry`) |
| ORM column | `legacy/application/models/airtime/om/BaseCcPlaylistcontents*.php`, `.../map/CcPlaylistcontentsTableMap.php` |
| Schema | `api/libretime_api/legacy/migrations/sql/schema.sql` (`tuneurl_id`) |
| Show `Trigger-Audio_<id>` in playlist | `legacy/application/views/scripts/playlist/update.phtml` |
| Experimental ffmpeg concat (unused by UI) | `legacy/.../rest/controllers/MediaController.php` (`isConcat`), `CcFiles::concateTriggerSound`, `analyzer/libretime_analyzer/pipeline/_ffmpeg.py` |
| Trigger detection algorithm (POC) | `src/main/java/com/tuneurl/webrtc/util/controller/OneSecondAudioStreamController.java`, `util/fingerprint/*`; explained in `docs/OneSecondAudioStreamController.md` |

Everything else under `legacy/`, `api/`, `playout/`, `analyzer/`, `worker/`, `shared/`, `api-client/` is upstream LibreTime. Keep diffs against upstream small.

## Rules

- **Never commit secrets.** No `uid`, API keys, passwords, certificates or real hostnames in new code. `config.yml` and `.env` are git-ignored; put values there, and document new keys in `config.template.yml` and `.env.example`. Old passwords and the old `uid` remain in git history (KI-2).
- **Do not add new browser-side calls to the TuneURL cloud.** New cloud integration goes server-side (ADR-0002).
- **Schema changes need a migration**, not a manual `ALTER TABLE` (ADR-0003).
- **Do not mutate uploaded media in place.** The `isConcat` path does this and is considered legacy (ADR-0001, KI-7).
- **Record significant decisions** as a new ADR in `docs/adr/` using `template.md`.
- **Update the docs** when you change a flow: ARCHITECTURE.md sections 6–8, and known-issues.md when you fix or find an issue.
- Do not edit vendored or generated content: `tuneurl/.m2/`, `node_modules/`, `legacy/public/js/libs/`, Propel `om/` classes except for the `tuneurl_id` column.
- Write commit messages in the imperative and reference the known-issue or ADR id when relevant (for example `Fix KI-1: show quota error state`).

## Build and run

LibreTime stack (Docker):

```bash
docker-compose run --rm api libretime-api migrate
docker-compose up -d
```

Then apply the patch as described in [docs/tuneurl/deployment.md](docs/tuneurl/deployment.md). The compose file uses upstream images, so local code changes only take effect after copying files into the containers (or after building custom images, once ADR-0003 is done).

Upstream LibreTime tooling still works per component (see each component's `Makefile`, for example `make -C analyzer test`, `make -C api test`). Legacy PHP tests: `legacy/tests`.

POC server (host, not Docker): `./build.sh [clean]`, `./run.sh`, `./kill.sh`; logs in `boot.log`; port 8281; MySQL schema `poctuneurl`.

## Known gotchas

- *"Max number of TuneURL have been created"* comes from the cloud, not from this code. It is a quota on the `uid`. See KI-1.
- Any code path that removes `cc_playlistcontents` rows must read their `tuneurl_id`s first and call `Application_Common_TuneUrl::deleteUnreferenced()` afterwards, or cloud records leak.
- The trigger clip is found by its title text `Trigger-Audio`; renaming it breaks interaction creation.
- The interaction is registered with seconds 0–5 of the file, not from the cue-in point.
- The production dialog has a **Fingerprint Version** field that this repo does not have yet (KI-3). Check the deployed files before assuming the repo matches production.
- Stream output must be MP3 for detection.
