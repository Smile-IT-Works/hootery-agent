<?php

declare(strict_types=1);

namespace Workbench\App\Events;

/**
 * Event classes in the workbench's events namespace whose names sit on the
 * edges of the name rule: one with a letter outside ASCII, one of exactly
 * 128 characters and one of 129.
 */
class Zápas {}

class EventWithANameAsLongAsTheServerTakesXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX {}

class EventWithANameAsLongAsTheServerTakesXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX {}
