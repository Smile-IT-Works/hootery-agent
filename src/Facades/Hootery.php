<?php

declare(strict_types=1);

namespace Siw\HooteryAgent\Facades;

use Illuminate\Support\Facades\Facade;
use Siw\HooteryAgent\HooteryAgent;

/**
 * The agent's public API.
 *
 * @method static void event(string $name)
 *
 * @see HooteryAgent
 */
class Hootery extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return HooteryAgent::class;
    }
}
