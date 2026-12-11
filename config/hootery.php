<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Hootery Agent
    |--------------------------------------------------------------------------
    |
    | The agent sends this app's requests and exceptions to a Hootery server.
    | It stays silent until it is switched on and has both a server URL and
    | the token issued for this environment (`php artisan hootery:token` on
    | the server), so installing the package alone never affects the app.
    |
    */

    'enabled' => filter_var(env('HOOTERY_ENABLED', true), FILTER_VALIDATE_BOOL),

    'url' => env('HOOTERY_URL'),

    'token' => env('HOOTERY_TOKEN'),

    /*
    | Request paths whose request signals are never sent, as patterns for
    | Request::is(). An exception during such a request is still sent. Keep
    | them narrow: a broad pattern silently drops real pages.
    */

    'ignore_paths' => [
        '_boost/*',
        'up',
    ],

    /*
    | The post is sent after the response (under PHP-FPM the visitor already
    | has the page), but the worker that served the page waits for it. These
    | budgets cap that wait: the connect timeout bounds an unreachable
    | server, the timeout a slow one. An empty or zero value keeps the
    | default, as no timeout at all would let a dead server hold the worker.
    */

    'connect_timeout' => (float) env('HOOTERY_CONNECT_TIMEOUT') ?: 0.2,

    'timeout' => (float) env('HOOTERY_TIMEOUT') ?: 0.5,

    /*
    | A request no route matched has no pattern to tell its secrets apart,
    | so its real path keeps only segments of plain lowercase words and
    | sends each other segment as {*}. Switched off, the raw path goes out
    | with the positions it would mask, to prove the rule: that sends real
    | secrets, so switch it off for local testing only. Only false, 0, off
    | or no switches it off, so an empty value or a typo keeps it on.
    */

    'mask' => env('HOOTERY_MASK') !== false && preg_match('/^(0|off|no)$/i', (string) env('HOOTERY_MASK')) !== 1,

    /*
    | The app's events travel through the app's queue, on its default
    | connection and, unless one is named here, its default queue. The send
    | runs off-request, so it gets its own, longer budget in seconds, both
    | to reach the server and for the whole post. An empty or zero value
    | keeps the default.
    */

    'queue' => env('HOOTERY_QUEUE'),

    'event_timeout' => (float) env('HOOTERY_EVENT_TIMEOUT') ?: 3.0,

    /*
    | Every event class in the app's events namespace is captured when the
    | app dispatches it, by its class name relative to that namespace
    | (GameUpdated, Admin\TeamSaved) and never with what the event holds.
    | Without a namespace here it is Events under the app's own (App\Events).
    | The lists hold such names as patterns for Str::is() (Admin\*), and a
    | full class name (GameUpdated::class) works the same: once `only` names
    | any, just those are sent; `except` is never sent and wins over `only`.
    | Events dispatched while an artisan command listed in `ignore_commands`
    | runs (db:seed, migrate:*) are not captured.
    */

    'events' => [
        'namespace' => null,
        'only' => [],
        'except' => [],
        'ignore_commands' => [],
    ],

];
