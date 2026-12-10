# LibreTime × TuneURL Integration

Add **TuneURL interactions** (tap-to-visit, pop-up messages and similar calls to action) to radio programming scheduled in [LibreTime](https://libretime.org). A station operator selects a track in a LibreTime playlist, attaches an interaction to it, and LibreTime plays an audible **trigger sound** in front of that track. Listener apps that run TuneURL audio fingerprinting recognise the trigger plus the following audio and show the interaction.

> Status: **proof of concept**. It runs on a single demo host and is deployed by copying patched files into stock LibreTime containers. See [Known issues](docs/tuneurl/known-issues.md) before you rely on it.

## What is in this repository

| Area | Path | What it is |
| --- | --- | --- |
| LibreTime (forked, 4.x) | `legacy/`, `api/`, `analyzer/`, `playout/`, `worker/`, `shared/`, `api-client/` | Upstream LibreTime source with TuneURL changes in the legacy PHP UI and the analyzer |
| TuneURL UI patch | `legacy/application/views/scripts/playlist/playlist.phtml`, `legacy/public/js/airtime/dashboard/dashboard.js`, `legacy/public/js/airtime/library/spl.js` | The **TuneURL** button and the *Adding interaction* dialog in the playlist editor |
| Playlist data model patch | `legacy/application/models/Playlist.php`, `legacy/application/models/airtime/**/CcPlaylistcontents*` | New `cc_playlistcontents.tuneurl_id` column |
| Analyzer patch | `analyzer/libretime_analyzer/pipeline/*` | Optional ffmpeg step that concatenates the trigger sound onto an uploaded track |
| TuneURL fingerprint POC server | `src/`, `pom.xml`, `build.sh`, `run.sh`, `kill.sh`, `db/` | Spring Boot 2.7 / Java 8 service (`webrtc.util`) for fingerprint calculation and trigger detection in a stream |
| Native fingerprinting | `jni/`, `audio/`, `script/` | C++ fingerprint engine (`fingerprintexec`) and helper scripts |
| Host provisioning | `setup-builder/`, `setup.sh`, `installer/` | Shell scripts for the EC2 demo host (Java, Maven, MySQL, Apache, Redis) |
| Docs | `docs/` | Upstream LibreTime docs plus the TuneURL docs listed below |

## Documentation

| Document | Read it when |
| --- | --- |
| [ARCHITECTURE.md](ARCHITECTURE.md) | You need the big picture: C4 diagrams, data flows, interfaces, constraints |
| [docs/tuneurl/deployment.md](docs/tuneurl/deployment.md) | You are installing LibreTime and applying the TuneURL patch |
| [docs/tuneurl/known-issues.md](docs/tuneurl/known-issues.md) | Something fails, for example *"Max number of TuneURL have been created"* |
| [docs/adr/](docs/adr/README.md) | You want to know why a design choice was made, or propose a new one |
| [docs/OneSecondAudioStreamController.md](docs/OneSecondAudioStreamController.md) | You work on trigger detection and fingerprint matching |
| [docs/tuneurl-architecture.md](docs/tuneurl-architecture.md) | You want the original POC architecture PDF |
| [CLAUDE.md](CLAUDE.md) | You are an AI coding agent (or a new developer) working in this repo |

## How it works, in one paragraph

In the playlist editor the operator clicks a track and then **TuneURL**. The browser downloads the first 5 seconds of that track from LibreTime, posts them with the website URL and pop-up message to the TuneURL cloud API (`create-tuneurl`), and receives a TuneURL id in the `x-tuneurl-id` response header. The UI then inserts the `Trigger-Audio` clip into the playlist directly before the track and stores the TuneURL id on that playlist row (`cc_playlistcontents.tuneurl_id`). On air, Liquidsoap plays trigger + track, Icecast streams it, and listener apps detect the trigger and look up the interaction by fingerprint. Removing the trigger row from the playlist calls `delete-tuneurl`. Full detail is in [ARCHITECTURE.md](ARCHITECTURE.md).

## Quick start

1. Install LibreTime with Docker and apply the TuneURL patch: follow [docs/tuneurl/deployment.md](docs/tuneurl/deployment.md).
2. Upload `Trigger-Audio.mp3` through the LibreTime UI and fix its metadata (step in the deployment guide).
3. Open **Playlists**, select a track, click **TuneURL**, enter a website and a pop-up message, and submit.

## Licence

LibreTime is AGPL-3.0 (see [LICENSE](LICENSE)). The TuneURL POC Java sources carry a BSD 3-Clause header from TuneURL Inc. Check with TuneURL before redistributing the combined work.
