<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Siw\HooteryAgent\HooteryAgent;
use Siw\HooteryAgent\HooteryAgentServiceProvider;
use Workbench\App\Events\GameUpdated;

it('binds one agent, so exceptions and the request they happen in share a buffer', function () {
    expect(app(HooteryAgent::class))->toBe(app(HooteryAgent::class));
});

it('listens to no app events while the agent is not enabled as the app boots', function () {
    expect(config('hootery.url'))->toBeNull()
        ->and(Event::hasListeners(GameUpdated::class))->toBeFalse();
});

it('boots the app with a setting that is broken, capturing no events, and logs it', function () {
    Log::spy();
    config([
        'hootery.enabled' => 'not-a-boolean',
        'hootery.url' => 'https://hootery.example.com',
        'hootery.token' => '1|secret',
        'hootery.events.namespace' => 'Workbench\App\Events',
    ]);

    (new HooteryAgentServiceProvider(app()))->boot();

    expect(Event::hasListeners(GameUpdated::class))->toBeFalse();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not start capturing events'
        && array_keys($context) === ['error']
        && filled($context['error']));
});

it('listens to the app events once the agent is enabled as the app boots', function () {
    config([
        'hootery.url' => 'https://hootery.example.com',
        'hootery.token' => '1|secret',
        'hootery.events.namespace' => 'Workbench\App\Events',
    ]);

    (new HooteryAgentServiceProvider(app()))->boot();

    expect(Event::hasListeners(GameUpdated::class))->toBeTrue();
});
