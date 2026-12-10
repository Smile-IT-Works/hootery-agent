<div align="center">
    <h1>Hootery Agent</h1>
</div>

Captures requests and exceptions and sends them to a Hootery cloud, along with the business events the app publishes.

## Installation

This version needs a Hootery server that takes the `signals` batch key and event signals.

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
| `HOOTERY_QUEUE` | none | The queue that published events travel on; none means the app's default queue. |
| `HOOTERY_EVENT_TIMEOUT` | `3` | Seconds a published event's post may take, both to reach the server and in all. |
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

Once deployed, any post that does not arrive (refused, unreachable, or failing for another reason) is logged in the app's own log as `Hootery agent could not deliver signals`, with the URL, status and error, at most once every ten minutes.

### Testing your app

Laravel runs the request lifecycle in feature tests too, so with `HOOTERY_URL` and `HOOTERY_TOKEN` in the `.env` every test request would post to the server. Switch the agent off in the app's `phpunit.xml`, next to the Pulse and Nightwatch switches:

```xml
<env name="HOOTERY_ENABLED" value="false"/>
```

## What the agent captures

Nothing needs calling: once configured, the agent hooks into Laravel's HTTP kernel and exception handler.

**Requests.** After every response is sent, one `request` signal: method, the route pattern as `path` (`/tournaments/{tournament}`, so all visits to one page group together), status code, duration (until the app has its response, so the work after it is left out) and start time (UTC, microseconds). The payload adds the real path (`/tournaments/17`), the route name and action, and the request's peak memory. The query string is never sent, and the value of a route parameter whose name looks secret (`token`, `signature`, `secret`, `hash`, `password`, `key`) is replaced by its name, so a password-reset link arrives as `/reset-password/{token}`. Paths are cut at 2048 characters.

A request no route matched (a 404 or 405, or one caught by a fallback route) has no pattern to tell its secrets apart, so all of them share the path `(no route)` and their real path keeps only plain segments: an optional leading dot, then words of at most 20 lowercase letters joined by `-`, `_` or `.`. Every other segment is sent as `{*}`, so `/wp-login.php` and `/.env` arrive as they are, while `/score/123/aZ9kQ…` arrives as `/score/{*}/{*}`. A route with a parameter that takes slashes (a catch-all such as `->where('any', '.*')`) keeps its own path, but its real path is cleaned the same way. With `HOOTERY_MASK=false` the raw path goes out instead, with `masked_segments` listing the positions the rule would mask (so do `0`, `off` and `no`); any other value, an empty one included, keeps masking on.

**Exceptions.** Every exception the app reports, as an `exception` signal: class, message (up to 65 535 characters), code, file and line, the PHP and Laravel versions, and a trace of up to 50 frames naming places and calls only, never argument values. Paths are relative to the app. An exception thrown while rendering a view is unwrapped to its real cause. A fatal error (out of memory, a time limit) is sent at once, since the request it ends never finishes.

A request and the exceptions reported during it share one `trace_id` and travel to the server in the same post.

### Limits

- **Exceptions outside web requests are not delivered yet.** Queue workers and console commands have no request end to send at, so the agent records nothing there. In a web request it holds at most 100 signals before the send.
- **Exceptions the app does not report are not captured**: those on the handler's don't-report list, those whose own `report()` method handles them, and those an earlier `reportable` callback stops by returning `false`.
- **Exception messages are sent as they are.** A database error's message contains its SQL with the bound values, which can include personal data. It goes only to your own Hootery server, but keep it in mind.
- **Livewire interactions all post to one URL**, so they group as a single route for now.
- **A request that never finishes normally** (a terminate middleware that throws, or under Octane an exception reported between requests) can leave signals behind that ride along with the next request's post.

## Publishing events

Besides what it captures on its own, the agent sends the business facts the app chooses to publish, such as a registration or a new post. Publish one where the fact happens, best in a model observer or a domain listener, so every path that creates it counts:

```php
use Siw\HooteryAgent\Facades\Hootery;

Hootery::event('user.registered');
```

**An event carries zero personal data: name the domain fact, never a person.** `user.registered` is right; a name with a user's id, email or name in it is not. The event is only its name and the moment of the call; the server drops anything else.

A name is lowercase letters and digits in words joined by single `.`, `-` or `_`, at most 64 characters. A name the server would refuse is dropped in the app with a warning in its log (`Hootery agent dropped an event with an invalid name`, at most once every ten minutes) and never sent.

The event gets its uuid and time when `Hootery::event()` is called, and travels through the app's queue as the job `Siw\HooteryAgent\Jobs\SendEvent`, so the app needs a queue worker running. The job is pushed only once the open database transactions commit, so a registration that rolls back never counts. It works the same from a web request, a queued job, a console command or a webhook handler.

- A send that may pass later (an unreachable or slow server, 429, 5xx) is retried up to five attempts in all, after 10 s, 1 min, 5 min and 15 min. After the last one the event is dropped with the usual `Hootery agent could not deliver signals` log line, never as a failed job.
- Any other answer is not retried. A reply that is not the ingest answer (a refused token, a validation error, a wrong host) is logged as `Hootery agent could not deliver signals`; an ingest answer that rejected the event is logged as `Hootery server rejected signals`, with the server's reasons. Each line appears at most once every ten minutes.
- `Hootery::event()` never throws into the app: a queue that is down or misconfigured loses the event, never the app's own work, and is logged as `Hootery agent could not queue an event` (at most once every ten minutes). Nothing is published while the agent is switched off.
- **On the `sync` queue connection the send runs inline**, so the call blocks for up to `HOOTERY_EVENT_TIMEOUT` and a failed send is not retried.

Events need a Hootery server that accepts them on its ingest (the `event` signal type).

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
