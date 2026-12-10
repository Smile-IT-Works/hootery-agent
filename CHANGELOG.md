# Release Notes

## Unreleased

Initial pre-release.

- The ingest batch key is now `signals` (`{"signals": [...]}`, was `events`), so the agent needs a Hootery server with that change.
- Every signal is posted as one envelope, `{type, trace_id, occurred_at, payload}`, with the fields of a request or an exception inside `payload`, so the agent needs a Hootery server that takes the envelope.
- The app's own events are captured with no code in the app: every class in the events namespace (`App\Events` by default) that the app dispatches is sent as an `event` signal carrying its name only, relative to the namespace, never the event's properties. New settings: `events.namespace`, `events.only`, `events.except` and `events.ignore_commands` in `config/hootery.php`, with `HOOTERY_QUEUE` and `HOOTERY_EVENT_TIMEOUT`.
- Captured events are buffered once their database transaction commits and handed to one queued `SendSignals` job: after the response in a web request, after each queued job and artisan command elsewhere, and whenever 100 events wait. The job is retried on a passing failure and never throws into the app.
- Events that the queue could not take are logged as `Hootery agent could not queue events`, and a failure while capturing as `Hootery agent could not capture an event`, each at most once every ten minutes.
- An event in a web request shares the request's `trace_id`, which ends with every request.
- An empty or zero `HOOTERY_CONNECT_TIMEOUT`, `HOOTERY_TIMEOUT` or `HOOTERY_EVENT_TIMEOUT` keeps the default instead of meaning no timeout.
