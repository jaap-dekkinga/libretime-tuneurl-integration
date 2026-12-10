# Architecture: LibreTime × TuneURL Integration

This document describes the system **as it is built today** (proof of concept, last code change September 2026) and the target direction. Decisions are recorded in [docs/adr/](docs/adr/README.md). Problems found during review are tracked in [docs/tuneurl/known-issues.md](docs/tuneurl/known-issues.md).

## 1. Goal and scope

**Goal.** Let a radio station attach a TuneURL interaction (open a website, show a pop-up message, and later other actions) to a specific moment in its LibreTime-scheduled programme, so that listeners on TuneURL-enabled apps get that interaction while they hear the audio.

**In scope**

- Creating, listing and deleting interactions from the LibreTime playlist editor.
- Placing the TuneURL trigger sound in the broadcast at the right point.
- Persisting the link between a playlist entry and a TuneURL id.
- The fingerprint POC server and native engine kept in this repo for trigger detection research.

**Out of scope**

- The TuneURL cloud API itself (AWS API Gateway + Lambda, owned by TuneURL). We are a client of it.
- Listener apps (iOS, Android, web SDK). They live in separate repositories.

## 2. Key concepts

| Term | Meaning |
| --- | --- |
| **Interaction** / **TuneURL** | A record in the TuneURL cloud: `name`, `description` (pop-up text), `type` (`open_page`, `save_page`, …), `info` (URL), plus the fingerprint of the audio it is bound to. Identified by a numeric TuneURL id. |
| **Trigger sound** | A fixed ~1 s audio clip (`Trigger-Audio.mp3`, `triggerSoundId=7` in the cloud) that tells a detector "a TuneURL follows". |
| **TuneURL audio segment** | The 5 s of programme audio right after the trigger. Its fingerprint is what the cloud matches to find the interaction. |
| **Fingerprint version** | The fingerprint algorithm generation used to register the segment (V1 today). The deployed UI exposes this as a dropdown; the code in this repo does not yet (see known issues). |
| **Quota** | The cloud limits how many TuneURLs one account (`uid`) can create. Exceeding it returns *"Max number of TuneURL have been created, contact the service desk for questions"*. |

## 3. C4 Level 1: System context

```mermaid
flowchart LR
    operator["Station operator<br/>(person)"]
    listener["Listener<br/>(person)"]

    subgraph station["Radio station"]
        lt["LibreTime + TuneURL patch<br/>(this repo)"]
    end

    cloud["TuneURL Cloud API<br/>AWS API Gateway, us-east-2<br/>create / delete / search-fingerprint"]
    apps["TuneURL-enabled listener apps<br/>iOS / Android / Web SDK"]
    poc["TuneURL fingerprint POC server<br/>(this repo, src/)"]

    operator -- "schedules playlists,<br/>adds interactions (browser)" --> lt
    lt -- "create-tuneurl / delete-tuneurl<br/>(HTTPS, from the legacy PHP server)" --> cloud
    lt -- "MP3 stream via Icecast" --> apps
    listener -- "listens, taps interaction" --> apps
    apps -- "search-fingerprint" --> cloud
    apps -. "web demo: evaluateOneSecondAudioStream" .-> poc
```

Note the trust boundary: the LibreTime legacy server talks to the TuneURL cloud through `Application_Common_TuneUrl` (`legacy/application/common/TuneUrl.php`). The account `uid` and API URL are read from the `tuneurl` section of `config.yml` and never reach the browser. Until December 2026 the browser called the cloud directly with the `uid` hard-coded in JavaScript; that `uid` is still in git history (KI-2).

## 4. C4 Level 2: Containers

```mermaid
flowchart TB
    browser["Operator browser<br/>LibreTime UI + dashboard.js TuneURL dialog"]

    subgraph compose["docker-compose (upstream LibreTime 4.x images)"]
        nginx["nginx :8080"]
        legacy["legacy<br/>PHP / Zend 1 / Propel<br/>patched via docker cp"]
        api["api<br/>Django REST"]
        pg[("postgres:15<br/>cc_playlistcontents.tuneurl_id")]
        mq[["rabbitmq"]]
        analyzer["analyzer<br/>Python + ffmpeg<br/>patched via docker cp"]
        playout["playout"]
        liq["liquidsoap"]
        ice["icecast :8000"]
        storage[("libretime_storage volume<br/>imported/…/Trigger-Audio.mp3")]
    end

    apache["Apache reverse proxy<br/>TLS :443 → 8080, :8443 → 8000"]
    cloud["TuneURL Cloud API"]

    subgraph pochost["Demo host (outside compose)"]
        java["webrtc.util Spring Boot :8281<br/>Java 8"]
        native["fingerprintexec (C++)"]
        mysql[("MySQL poctuneurl")]
    end

    browser --> apache --> nginx --> legacy
    nginx --> api
    legacy -- "create-tuneurl / delete-tuneurl" --> cloud
    legacy --> pg
    api --> pg
    legacy -- "analyzer message<br/>(isConcat)" --> mq --> analyzer
    analyzer --> storage
    legacy --> storage
    playout --> pg
    playout --> liq --> ice
    liq --> storage
    apache --> ice
    java --> native
    java --> mysql
```

| Container | Tech | Responsibility in the integration | Source |
| --- | --- | --- | --- |
| legacy | PHP, Zend 1, Propel, jQuery | TuneURL button, dialog, call to cloud, trigger insertion, `tuneurl_id` persistence | `legacy/` |
| api | Django | Schema owner; `tuneurl_id` is in `api/libretime_api/legacy/migrations/sql/schema.sql` | `api/` |
| postgres | PostgreSQL 15 | Stores playlists and `tuneurl_id` | — |
| analyzer | Python, ffmpeg | Alternative path: `concat:` trigger + track into one file | `analyzer/libretime_analyzer/pipeline/` |
| playout / liquidsoap / icecast | Liquidsoap, Icecast | Unchanged; plays trigger clip then track; stream must be **MP3** | upstream |
| webrtc.util | Spring Boot 2.7, Java 8, MySQL | POC: save stream, calculate fingerprints, detect trigger in 100 ms steps | `src/`, `db/` |
| fingerprintexec | C++ (FFT, spectrogram, pair matching) | Native fingerprint engine called by the POC server | `jni/` |

## 5. C4 Level 3: Components of the TuneURL patch in `legacy`

```mermaid
flowchart LR
    subgraph ui["Browser (legacy/public)"]
        phtml["playlist.phtml<br/>TuneURL button + modal form"]
        dash["dashboard.js<br/>idForm submit, extractAudioSegment()"]
        spl["spl.js<br/>fnAddItems(items, after, type, tuneurlId)"]
    end

    subgraph php["PHP (legacy/application)"]
        pc["PlaylistController::addItemsAction<br/>reads tuneurlId"]
        pcc["PlaylistController::createTuneurlAction<br/>proxies create-tuneurl"]
        tu["Common TuneUrl<br/>create / delete / deleteUnreferenced<br/>uid from config.yml"]
        pl["Model Playlist::addAudioClips / buildEntry<br/>sets tuneurl_id"]
        orm["CcPlaylistcontents (Propel)<br/>getDbTuneurlId / setDbTuneurlId"]
        upd["update.phtml<br/>shows title_tuneurlId"]
        media["rest MediaController::putAction<br/>isConcat → CcFiles::concateTriggerSound"]
        mqm["RabbitMq::SendMessageToAnalyzer<br/>triggerSoundPath"]
    end

    phtml --> dash
    dash --> spl --> pc --> pl --> orm
    dash --> pcc --> tu
    pl -- "rows removed" --> tu
    orm --> upd
    media --> mqm
```

## 6. Runtime flows

### 6.1 Create an interaction

```mermaid
sequenceDiagram
    actor Op as Operator
    participant UI as LibreTime UI (dashboard.js)
    participant LT as LibreTime legacy (PHP)
    participant TC as TuneURL Cloud
    participant DB as Postgres

    Op->>UI: click track, click "TuneURL"
    Op->>UI: enter Website + Pop-up Message, Submit
    UI->>LT: GET api/get-media/file/{id}/download/true
    LT-->>UI: audio file
    UI->>UI: extractAudioSegment(0s, 5s) and encode
    UI->>LT: POST playlist/create-tuneurl (multipart: name, msg, website, mp3file)
    LT->>TC: POST create-tuneurl (adds type=open_page, triggerSoundId=7, source_libretime=1, uid from config.yml)
    alt success
        TC-->>LT: 200, header x-tuneurl-id
        LT-->>UI: {"tuneurlId": ...}
        UI->>LT: POST playlist/add-items (Trigger-Audio, before track, tuneurlId)
        LT->>DB: INSERT cc_playlistcontents (..., tuneurl_id)
        UI-->>Op: "TuneURL Created Successfully!"
    else quota reached or other error
        TC-->>LT: 4xx/5xx with message
        LT-->>UI: 502 {"error": message}
        UI-->>Op: error text in dialog; quota errors say that retrying will not help
    end
```

### 6.2 Delete an interaction

The server deletes the cloud record whenever the last `cc_playlistcontents` row that holds its `tuneurl_id` is removed. That covers clicking ✕ on the row (`Playlist::delAudioClips`), clearing a playlist (`deleteAllFilesFromPlaylist`), deleting a playlist (`deletePlaylists`), and deleting the trigger file (`StoredFile::delete`, `DeleteFileFromAllPlaylists`). The ids are read before the rows go, and `Application_Common_TuneUrl::deleteUnreferenced` calls `delete-tuneurl` afterwards. A failed delete is logged as a warning and never blocks the playlist change. There is no retry or reconciliation yet, and records orphaned before this change are not cleaned up.

### 6.3 Broadcast and detection

1. Playout schedules the playlist; Liquidsoap plays `Trigger-Audio` (~1.4 s) and then the track.
2. Icecast streams MP3 (Ogg must be switched off, see deployment guide).
3. A listener app fingerprints incoming audio, finds the trigger, fingerprints the next ~5 s, and calls `search-fingerprint`. The best match above a threshold returns the interaction (`type`, `info`, `description`).
4. The app shows the pop-up for ~7 s and opens `info` if the listener accepts.

For the POC server's detection algorithm (100 ms steps, 5 × 20 ms fingerprints, accepted patterns "N P N N N", "N P P P P", "P P P P N") see [docs/OneSecondAudioStreamController.md](docs/OneSecondAudioStreamController.md).

### 6.4 Alternative: bake the trigger into the file

`PUT /rest/media/{id}` with `{"isConcat": true, "targetFileName": …}` sends a RabbitMQ message with `triggerSoundPath`; the analyzer runs `ffmpeg -i concat:trigger|track -c copy track -y`, overwriting the track in place. No UI code calls this today. It is destructive (the original file is replaced) and is kept only as an experiment; see [ADR-0001](docs/adr/0001-trigger-as-playlist-item.md).

## 7. Data model

| Store | Object | Change |
| --- | --- | --- |
| Postgres (LibreTime) | `cc_playlistcontents.tuneurl_id INTEGER NULL` | Added. Set only on the Trigger-Audio row inserted for an interaction. 0 or NULL means "no interaction". |
| Postgres (LibreTime) | `cc_files` row for `Trigger-Audio.mp3` | Created by upload, then metadata patched by SQL (length 1.44 s, cue-out) |
| TuneURL cloud | TuneURL record | Created per interaction, owned by the shared `uid` |
| MySQL `poctuneurl` (POC server) | `audio_stream_channel`, `audio_stream_data`, `fingerprints`, `sdk_user`, `session_data`, `ldap_info` | POC only, not used by LibreTime |

Schemas: block contents (`cc_blockcontents`) have patched Propel classes too, but smart blocks do not yet carry `tuneurl_id` end to end.

## 8. External interfaces

| Interface | Direction | Contract (observed) |
| --- | --- | --- |
| `POST <tuneurl.api_url>/create-tuneurl` (currently `https://pnz3vadc52.execute-api.us-east-2.amazonaws.com/dev`) | legacy server → cloud | multipart: `name`, `description`, `type`, `info`, `triggerSoundId`, `source_libretime`, `uid`, `mp3file`. Returns id in `x-tuneurl-id` header. Quota-limited per `uid`. |
| `GET <tuneurl.api_url>/delete-tuneurl?id=&uid=` | legacy server → cloud | Deletes one TuneURL. Non-2xx responses are logged. |
| `POST …/dev/search-fingerprint` | apps → cloud | Fingerprint lookup, returns TAG list (`id`, `name`, `description`, `type`, `info`, `matchPercentage`). |
| `POST /dev/v3/evaluateOneSecondAudioStream?offset=` and siblings | web demo → POC server | Swagger UI at the POC server; see `docs/TuneUrl-SwaggerUIforJavaTuneUrlAPIserver.png`. |

There is no written API specification from TuneURL in this repo. Treat the table above as reverse-engineered and confirm with TuneURL before building on it.

## 9. Constraints

- **Cloud quota.** The account behind the shared `uid` has a cap on created TuneURLs. Every station and every test uses the same `uid`, so the cap is shared and is now reached (observed December 2026). Deletes only free quota if the delete call succeeds.
- **Audio format.** The stream must be MP3; the trigger clip's metadata must be correct or Liquidsoap cuts it.
- **Timing.** The interaction is bound to the first 5 s of the track. Cue-in changes, crossfades or fades on the trigger/track boundary can change what listeners actually hear and break matching.
- **Upstream images.** `docker-compose.yml` pulls stock `ghcr.io/libretime/*` images; the patch is applied by `docker cp` into running containers and is lost when containers are recreated.
- **Audio trimming in the browser.** The cloud calls run on the server, but the 5 s clip is still cut and encoded in the operator's browser.

## 10. Quality attributes and risks

| Attribute | Current state | Risk |
| --- | --- | --- |
| Security | `uid` and `config.yml` passwords were removed from tracked files in December 2026 but remain in git history | High until the passwords are changed on every host and TuneURL issues a new `uid` |
| Reliability | Server deletes cloud records when rows are removed; no retry, no reconciliation | Failed deletes and records orphaned before December 2026 still consume quota |
| Maintainability | Patch spread across ~25 legacy files, deployed by hand | Upgrading LibreTime overwrites it |
| Observability | `console.log` only | Failures invisible to operators and support |
| Portability | Hard-coded hostnames (EC2, `tuneurl-demo.com`) | Each new station needs code edits |

## 11. Target direction

The recommended evolution, in order. Each step has an ADR.

1. **Move cloud calls server-side** behind a small LibreTime-side TuneURL service that holds per-station credentials, enforces and reports quota, and logs every call ([ADR-0002](docs/adr/0002-server-side-tuneurl-gateway.md)).
2. **Ship the patch as a build, not a copy**: custom `legacy` and `analyzer` images built from this repo, plus a proper DB migration for `tuneurl_id` ([ADR-0003](docs/adr/0003-package-patch-as-images.md)).
3. **Reconcile** playlist rows and cloud records on a schedule (worker task) so deleted playlists free quota.
4. Expose **fingerprint version** and interaction **type** in the dialog from configuration rather than hard-coded values.

## 12. Open questions

- What is the quota per `uid`, can TuneURL raise it, and can each station get its own `uid` or API key?
- Does `delete-tuneurl` actually decrement the quota counter?
- Is there an endpoint to list TuneURLs per `uid`, needed for reconciliation?
- Which fingerprint versions does the cloud accept besides V1, and do listener apps support all of them?
- Where does the deployed UI (with the Fingerprint Version dropdown) live? Its source is not in this repo.
- Should smart blocks and shows (not only static playlists) support interactions?
