<?php

declare(strict_types=1);

namespace Siw\HooteryAgent\Tests\Concerns;

/**
 * Sets the agent up before the app boots, as an app's .env does, with the
 * workbench's events as the app's own. The agent registers its event
 * listeners at boot, and only when it is enabled by then.
 */
trait EnablesAgentAtBoot
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'hootery.url' => 'https://hootery.example.com',
            'hootery.token' => '1|secret',
            'hootery.events.namespace' => 'Workbench\App\Events',
        ]);
    }
}
