<?php

declare(strict_types=1);

namespace App\Update;

enum Channel: string
{
    case Stable = 'stable';
    case Candidate = 'candidate';
    case Edge = 'edge';
}
