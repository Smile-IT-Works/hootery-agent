<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Siw\HooteryAgent\HooteryAgent;
use Siw\HooteryAgent\HooteryAgentServiceProvider;

it('merges the agent config under the hootery key with safe defaults', function () {
    expect(config('hootery'))->toBe([
        'enabled' => true,
        'url' => null,
        'token' => null,
        'ignore_paths' => ['_boost/*', 'up'],
        'connect_timeout' => 0.2,
        'timeout' => 0.5,
        'mask' => true,
        'queue' => null,
        'event_timeout' => 3.0,
        'events' => [
            'namespace' => null,
            'only' => [],
            'except' => [],
            'ignore_commands' => [],
        ],
    ]);
});

it('takes the events namespace from the config, without its outer backslashes', function () {
    config(['hootery.events.namespace' => '\\Domain\\Events\\']);

    expect(app(HooteryAgent::class)->eventNamespace())->toBe('Domain\Events');
});

it('takes the Events namespace under the app\'s own when none is set', function () {
    app()->setBasePath(dirname(__DIR__, 2));
    app()->useAppPath(dirname(__DIR__, 2).'/src');

    expect(app(HooteryAgent::class)->eventNamespace())->toBe('Siw\HooteryAgent\Events');
});

it('falls back to App\Events when the app\'s namespace cannot be detected, and logs it', function () {
    Log::spy();
    app()->useAppPath(sys_get_temp_dir());
    expect(fn () => app()->getNamespace())->toThrow(RuntimeException::class);

    expect(app(HooteryAgent::class)->eventNamespace())->toBe('App\Events');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not detect the app namespace'
        && $context === ['namespace' => 'App\Events', 'error' => 'Unable to detect application namespace.']);
});

it('publishes the config file as config/hootery.php', function (string $tag) {
    // Checked on the mapping, not by publishing: a file written into the
    // skeleton's config folder is loaded by every parallel worker.
    $paths = ServiceProvider::pathsToPublish(HooteryAgentServiceProvider::class, $tag);

    expect($paths)->toHaveCount(1)
        ->and(realpath(array_key_first($paths)))->toBe(realpath(dirname(__DIR__, 2).'/config/hootery.php'))
        ->and(array_values($paths))->toBe([config_path('hootery.php')]);
})->with(['hootery-agent', 'hootery-agent-config']);

it('is enabled once switched on with a url and a token', function () {
    config(['hootery.url' => 'https://hootery.test', 'hootery.token' => '1|secret']);

    expect(app(HooteryAgent::class)->isEnabled())->toBeTrue();
});

it('stays silent without a url, without a token or when switched off', function (array $overrides) {
    config(['hootery.url' => 'https://hootery.test', 'hootery.token' => '1|secret', ...$overrides]);

    expect(app(HooteryAgent::class)->isEnabled())->toBeFalse();
})->with([
    'no url' => [['hootery.url' => null]],
    'empty url' => [['hootery.url' => '']],
    'no token' => [['hootery.token' => null]],
    'empty token' => [['hootery.token' => '']],
    'switched off' => [['hootery.enabled' => false]],
]);

it('reads the usual ways of writing on and off in HOOTERY_ENABLED', function (string $value, bool $enabled) {
    $_SERVER['HOOTERY_ENABLED'] = $_ENV['HOOTERY_ENABLED'] = $value;

    $config = require dirname(__DIR__, 2).'/config/hootery.php';

    unset($_SERVER['HOOTERY_ENABLED'], $_ENV['HOOTERY_ENABLED']);
    expect($config['enabled'])->toBe($enabled);
})->with([
    ['true', true], ['1', true], ['on', true], ['yes', true],
    ['false', false], ['0', false], ['off', false], ['no', false],
]);

it('switches masking off only for the usual ways of writing off in HOOTERY_MASK, so a typo or an empty value keeps it on', function (?string $value, bool $mask) {
    if ($value !== null) {
        $_SERVER['HOOTERY_MASK'] = $_ENV['HOOTERY_MASK'] = $value;
    }

    $config = require dirname(__DIR__, 2).'/config/hootery.php';

    unset($_SERVER['HOOTERY_MASK'], $_ENV['HOOTERY_MASK']);
    expect($config['mask'])->toBe($mask);
})->with([
    'unset' => [null, true],
    'true' => ['true', true],
    'empty' => ['', true],
    'a typo' => ['ture', true],
    'false' => ['false', false],
    'false in brackets' => ['(false)', false],
    'zero' => ['0', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'off in capitals' => ['OFF', false],
]);

it('falls back to the default timeout when its variable is empty or zero, as that would mean no timeout', function (string $variable, string $key, float $default, string $value) {
    $_SERVER[$variable] = $_ENV[$variable] = $value;

    $config = require dirname(__DIR__, 2).'/config/hootery.php';

    unset($_SERVER[$variable], $_ENV[$variable]);
    expect($config[$key])->toBe($default);
})->with([
    'the connect timeout' => ['HOOTERY_CONNECT_TIMEOUT', 'connect_timeout', 0.2],
    'the timeout' => ['HOOTERY_TIMEOUT', 'timeout', 0.5],
    'the event timeout' => ['HOOTERY_EVENT_TIMEOUT', 'event_timeout', 3.0],
])->with([
    'empty' => [''],
    'zero' => ['0'],
]);

it('reads a timeout from its variable', function (string $variable, string $key) {
    $_SERVER[$variable] = $_ENV[$variable] = '1.5';

    $config = require dirname(__DIR__, 2).'/config/hootery.php';

    unset($_SERVER[$variable], $_ENV[$variable]);
    expect($config[$key])->toBe(1.5);
})->with([
    'the connect timeout' => ['HOOTERY_CONNECT_TIMEOUT', 'connect_timeout'],
    'the timeout' => ['HOOTERY_TIMEOUT', 'timeout'],
    'the event timeout' => ['HOOTERY_EVENT_TIMEOUT', 'event_timeout'],
]);
