<?php

declare(strict_types=1);

namespace Workbench\App\Events;

class GameUpdated
{
    public function __construct(public string $coachEmail = 'coach@example.com') {}
}
