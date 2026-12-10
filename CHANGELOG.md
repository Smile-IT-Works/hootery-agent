# Release Notes

## Unreleased

Initial pre-release.

- The ingest batch key is now `signals` (`{"signals": [...]}`, was `events`), so the agent needs a Hootery server with that change.
- `Hootery::event('user.registered')` publishes a business event. It is sent through the app's queue (`SendEvent`), only after the open database transactions commit, retried on a passing failure and never thrown into the app. New settings: `HOOTERY_QUEUE` and `HOOTERY_EVENT_TIMEOUT`. Needs a Hootery server that ingests events.
