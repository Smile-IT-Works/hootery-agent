# Release Notes

## Unreleased

Initial pre-release.

- The ingest batch key is now `signals` (`{"signals": [...]}`, was `events`), so the agent needs a Hootery server with that change.
- `Hootery::event('user.registered')` publishes a business event. It is sent through the app's queue (`SendEvent`), only after the open database transactions commit, retried on a passing failure and never thrown into the app. New settings: `HOOTERY_QUEUE` and `HOOTERY_EVENT_TIMEOUT`. Needs a Hootery server that ingests events.
- An event the queue could not take is logged as `Hootery agent could not queue an event`, at most once every ten minutes, instead of being lost silently.
- A `SendEvent` job run without a queue job (its handler called directly) logs the drop of a failed send instead of losing the event silently.
- An empty or zero `HOOTERY_CONNECT_TIMEOUT`, `HOOTERY_TIMEOUT` or `HOOTERY_EVENT_TIMEOUT` keeps the default instead of meaning no timeout.
