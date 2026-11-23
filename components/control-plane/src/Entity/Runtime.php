<?php

declare(strict_types=1);

namespace App\Entity;

enum Runtime: string
{
    case Static = 'static';
    case Php = 'php';
    case PhpLegacy = 'php-legacy';
    case Compose = 'compose';
}
