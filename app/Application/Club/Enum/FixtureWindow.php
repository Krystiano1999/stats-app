<?php

declare(strict_types=1);

namespace App\Application\Club\Enum;

enum FixtureWindow: string
{
    case Recent = 'recent';
    case Upcoming = 'upcoming';
}
