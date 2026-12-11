<div align="center">
    <h1>Hootery Agent</h1>
</div>

Captures an app's requests, its exceptions and the events it dispatches, and sends them to a Hootery cloud.

## Installation

This version needs a Hootery server that takes the signal envelope: every item of the `signals` batch is `{type, trace_id, occurred_at, payload}`, with the signal's own fields inside `payload`, and `event` is one of the types.

The package is not on Packagist, so Composer fetches it from its GitHub repository. Add the repository to the app's `composer.json`:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/Smile-IT-Works/hootery-agent"
    }
]
```

Then require it:

```bash
composer require siw/hootery-agent:dev-main
```

You may publish all of the package's resources at once:

```bash
php artisan vendor:publish --tag="hootery-agent"
```

Or, you may publish each resource individually:

### Publishing the Configuration File

```bash
php artisan vendor:publish --tag="hootery-agent-config"
```

## Configuration

Set the server and this environment's token in the app's `.env`. The token is issued on the Hootery server with `php artisan hootery:token {project} {environment}`.

```dotenv
HOOTERY_URL=https://hootery.example.com
HOOTERY_TOKEN=1|xxxxxxxx
```

| Variable | Default | Meaning |
| --- | --- | --- |
| `HOOTERY_ENABLED` | `true` | Switches the agent off for this environment when `false`. |
| `HOOTERY_URL` | none | Base URL of the Hootery server. |
| `HOOTERY_TOKEN` | none | The token issued for this project and environment. |
| `HOOTERY_CONNECT_TIMEOUT` | `0.2` | Seconds to reach the server before the post is given up. |
| `HOOTERY_TIMEOUT` | `0.5` | Seconds the whole post may take before it is given up. |
| `HOOTERY_QUEUE` | none | The queue that captured events travel on; none means the app's default queue. |
| `HOOTERY_EVENT_TIMEOUT` | `3` | Seconds a post of captured events may take, both to reach the server and in all. |
| `HOOTERY_MASK` | `true` | Cleans the real path of a request no route matched, or of a catch-all route (see below). `false`, `0`, `off` or `no` sends it raw with the positions it would mask, to check the rule; **local testing only**, since it sends real secrets. |

The agent stays silent until it has both a URL and a token, so installing the package alone never affects the app.

To skip requests that are noise, list their paths in `ignore_paths` in the published `config/hootery.php`, as patterns for `Request::is()` (the default skips Laravel Boost's dev tool, `_boost/*`, and Laravel's health check, `up`). Only the request signal is skipped: an exception during such a request is still sent. Keep the patterns narrow, since a broad one silently drops real pages.

The agent posts each request's signals after the response is sent. Under PHP-FPM (and LiteSpeed) the visitor already has the page by then; under Apache mod_php or `php artisan serve` the connection can stay open until the post is done. Either way the PHP worker that served the page waits, for up to the timeouts above. A failed or slow post is dropped, never retried. On a busy production site, keep the timeouts low: until the agent batches its posts, a struggling Hootery server costs every page view up to that much worker time.

Check the connection:

```bash
php artisan hootery:test
```

It prints the project and environment the token belongs to, warns when that environment differs from the app's `APP_ENV`, and exits with a failure code when the agent is off, not set up, rejected or unreachable. Add it to each environment's deploy script as a warning, so a wrong `HOOTERY_URL` or `HOOTERY_TOKEN` shows up in the deploy output instead of leaving Hootery quietly empty, while a Hootery outage never stops a deploy:

```bash
php artisan hootery:test || true
```

Once deployed, any post that does not arrive (refused, unreachable, or failing for another reason) is logged in the app's own log as the error `Hootery agent could not deliver signals`, with the URL, status and error, at most once every ten minutes.

### Testing your app

Laravel runs the request lifecycle in feature tests too, so with `HOOTERY_URL` and `HOOTERY_TOKEN` in the `.env` every test request would post to the server, and every event a test dispatches would be captured. Switch the agent off in the app's `phpunit.xml`, next to the Pulse and Nightwatch switches:

```xml
<env name="HOOTERY_ENABLED" value="false"/>
```

## What the agent captures

Nothing needs calling: once configured, the agent hooks into Laravel's HTTP kernel and exception handler, and listens for the app's own events.

Every signal is one envelope: its `type`, a `trace_id`, the time it happened as `occurred_at` (UTC, microseconds) and a `payload` with the fields of its type.

**Requests.** After every response is sent, one `request` signal, timed at the request's start. Its payload: method, the route pattern as `path` (`/tournaments/{tournament}`, so all visits to one page group together), status code, duration (until the app has its response, so the work after it is left out), the real path as `url_path` (`/tournaments/17`), the route name and action, and the request's peak memory. The query string is never sent, and the value of a route parameter whose name looks secret (`token`, `signature`, `secret`, `hash`, `password`, `key`) is replaced by its name, so a password-reset link arrives as `/reset-password/{token}`. Paths are cut at 2048 characters.

A request no route matched (a 404 or 405, or one caught by a fallback route) has no pattern to tell its secrets apart, so all of them share the path `(no route)` and their real path keeps only plain segments: an optional leading dot, then words of at most 20 lowercase letters joined by `-`, `_` or `.`. Every other segment is sent as `{*}`, so `/wp-login.php` and `/.env` arrive as they are, while `/score/123/aZ9kQ…` arrives as `/score/{*}/{*}`. A route with a parameter that takes slashes (a catch-all such as `->where('any', '.*')`) keeps its own path, but its real path is cleaned the same way. With `HOOTERY_MASK=false` the raw path goes out instead, with `masked_segments` listing the positions the rule would mask (so do `0`, `off` and `no`); any other value, an empty one included, keeps masking on.

**Exceptions.** Every exception the app reports, as an `exception` signal. Its payload: class, message (up to 65 535 characters), code, file and line, the PHP and Laravel versions, and a trace of up to 50 frames naming places and calls only, never argument values. Paths are relative to the app. An exception thrown while rendering a view is unwrapped to its real cause. A fatal error (out of memory, a time limit) is sent at once, since the request it ends never finishes.

**Events.** Every event class of the app that the app dispatches, as an `event` signal. Its payload: a uuid and the event's name, nothing else. See [Events](#events).

A request and the exceptions reported during it share one `trace_id` and travel to the server in the same post. The events dispatched during it carry the same `trace_id` and travel apart, through the app's queue.

### Limits

- **Exceptions outside web requests are not delivered yet.** Queue workers and console commands have no request end to send at, so the agent records nothing there. In a web request it holds at most 100 signals before the send.
- **Exceptions the app does not report are not captured**: those on the handler's don't-report list, those whose own `report()` method handles them, and those an earlier `reportable` callback stops by returning `false`.
- **Exception messages are sent as they are.** A database error's message contains its SQL with the bound values, which can include personal data. It goes only to your own Hootery server, but keep it in mind.
- **Livewire interactions all post to one URL**, so they group as a single route for now.
- **A request that never finishes normally** (a terminate middleware that throws, or under Octane an exception reported between requests) can leave signals behind that ride along with the next request's post.
- **A command that never ends** (a daemon of the app's own) hands its events over only each time 100 of them wait.

## Events

The agent captures the app's own events with no code in the app. An event is a class in the app's events namespace, as `php artisan make:event` creates it. Every time the app dispatches one, the agent sends an `event` signal: the event's name, a uuid and the time.

**An event carries its name only, never the event's properties, so no personal data leaves the app with it.** The agent reads nothing of the event object but its class name: the model, the email address or whatever else the event holds stays in the app.

- **The name is the class, relative to the events namespace**: `App\Events\GameUpdated` is `GameUpdated`, `App\Events\Admin\TeamSaved` is `Admin\TeamSaved`.
- **A renamed or moved class is a new event.** Hootery does not match old names to new ones.
- **Everything is captured until excluded**, wherever it is dispatched: web requests, queued jobs, the scheduler, artisan commands and seeders.
- **An app listener that returns `false` hides the event.** Laravel then stops calling the listeners that follow, and the agent's runs after the app's own listeners for the class.
- An event dispatched inside a database transaction counts once the transaction commits. One that rolls back is never sent.
- Only an object of a class in the namespace counts: a class elsewhere and a string event (`event('order.paid')`) are not captured. An anonymous class, a name with letters outside ASCII and a name longer than 128 characters are dropped with a warning in the app's log (`Hootery agent dropped an event with an invalid name`, at most once every ten minutes).

### Choosing what is captured

The lists live in the published `config/hootery.php`:

```php
'events' => [
    'namespace' => null,
    'only' => [],
    'except' => ['Admin\*'],
    'ignore_commands' => ['db:seed'],
],
```

| Key | Default | Meaning |
| --- | --- | --- |
| `namespace` | none | The namespace whose classes are events. None means `Events` under the app's own namespace (`App\Events`), which Laravel reads from the app's `composer.json` as the app boots; naming it here skips that read. An app whose namespace cannot be detected gets `App\Events`, with a warning in its log. |
| `only` | empty | Once it names any event, only those are sent. Empty means all. |
| `except` | empty | These events are never sent. Wins over `only`. |
| `ignore_commands` | empty | Events dispatched while one of these artisan commands runs are not captured. The command is the one that was run: a seeder started by `migrate:fresh --seed` runs under `migrate:fresh`. |

`only` and `except` hold event names relative to the namespace and `ignore_commands` holds command names, all as patterns for `Str::is()`, so `Admin\*` and `migrate:*` work. An event may also be named by its full class name, so `GameUpdated::class` works the same as `GameUpdated`.

### How events travel

Captured events wait in a buffer of their own, so a flood of them cannot push out a request or an exception. The buffer is handed to the app's queue as one job, `Siw\HooteryAgent\Jobs\SendSignals`, which posts all of it in one request, so the app needs a queue worker running. The hand-over happens:

- in a web request, once the response is sent;
- outside a web request, after every attempt of a queued job, however it ended (processed, failed, or thrown and kept for a retry), and after each artisan command;
- anywhere, as soon as 100 events wait: the full buffer becomes one job and nothing is dropped.

An event in a web request carries that request's `trace_id`; outside a web request it has none.

- A send that may pass later (an unreachable or slow server, 429, 5xx) is retried up to five attempts in all, after 10 s, 1 min, 5 min and 15 min, each retried attempt logged as the warning `Hootery agent will retry delivering signals`. The server counts an event's uuid once, so a retry never doubles it. After the last attempt the events are dropped with the usual error `Hootery agent could not deliver signals`, never as a failed job.
- Any other answer is not retried. A reply that is not the ingest answer (a refused token, a validation error, a wrong host) is logged as the error `Hootery agent could not deliver signals`; an ingest answer that rejected events is logged as the error `Hootery server rejected signals`, with the server's reasons. Each line appears at most once every ten minutes.
- The agent never throws into the app. A queue that is down or misconfigured loses the events, never the app's own work, and is logged as the error `Hootery agent could not queue events`; a failure while capturing is logged as the error `Hootery agent could not capture an event`. A setting so broken that the listeners cannot be set up leaves the app booting without them, with the warning `Hootery agent could not start capturing events`. Each line appears at most once every ten minutes. Nothing is captured while the agent is not enabled as the app boots.
- Nothing is captured while the agent's own job is pushed or processed, and the end of that job hands nothing over, so an app listener on the queue's own events (`JobProcessed`, `JobQueued`) that dispatches an app event cannot make one send cause the next.
- **On the `sync` queue connection the send runs inline** at the hand-over, so that moment blocks for up to `HOOTERY_EVENT_TIMEOUT` and a failed send is not retried. In a web request that is after the response, except when 100 events fill the buffer before it.

Events need a Hootery server that takes the signal envelope and the `event` type on its ingest.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Hootery Agent! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [Pavol Bucko](https://github.com/pbucko1)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
