<?php

declare(strict_types=1);

namespace App\Security;

enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Editor = 'editor';
    case Readonly = 'readonly';
    /** Platform role: membership without project */
    case Operator = 'operator';
}
