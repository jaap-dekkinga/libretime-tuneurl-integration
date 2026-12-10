# ADR-0001: Insert the trigger sound as a separate playlist item

- **Status:** Accepted (records the decision already built)
- **Date:** 2026-12-10 (decision made in 2024 POC)
- **Deciders:** TuneURL integration team

## Context

Listener apps find an interaction by detecting a ~1 s trigger sound and then fingerprinting the ~5 s of audio after it. LibreTime must therefore air the trigger immediately before the audio that the interaction was registered with. LibreTime schedules files through playlists, smart blocks and shows; Liquidsoap plays them in order.

## Options considered

1. **Trigger as its own playlist item.** Insert the `Trigger-Audio` library file before the chosen track and store the TuneURL id on that playlist row.
2. **Bake the trigger into the track file.** Concatenate trigger + track with ffmpeg in the analyzer (implemented as the `isConcat` path).
3. **Inject at playout time.** Liquidsoap inserts the trigger based on schedule metadata.

## Decision

Option 1. It needs no change to playout, keeps the original media untouched, lets the operator see and remove the interaction in the playlist, and is reversible.

Option 2 overwrites the original file (`-y` in place), ties one interaction to every use of the track and depends on `concat:` + stream copy, which is fragile across encodings. Option 3 gives the most precise timing but needs Liquidsoap and playout changes that are expensive to maintain against upstream.

## Consequences

- Positive: no media mutation; visible and editable in the UI; works with stock playout.
- Negative: only static playlists carry `tuneurl_id`; smart blocks and direct show scheduling do not. Crossfades between trigger and track can damage detection; set no fade on those boundaries. Deleting a playlist does not delete the cloud record.
- Follow-up: remove or hide the unused `isConcat` path (known issue KI-7); revisit option 3 if timing accuracy becomes a problem.
