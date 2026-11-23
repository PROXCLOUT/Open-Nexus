<?php

declare(strict_types=1);

namespace App\Entity;

enum Isolation: string
{
    case Standard = 'standard';
    case Hardened = 'hardened';
    case Dedicated = 'dedicated';
}
