<?php

declare(strict_types=1);

namespace App\Security;

/** Platform role `operator`; per customer `owner`/`admin`; per subscription `developer`/`editor`/`readonly`. */
enum Role: string
{
    case Operator = 'operator';
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Editor = 'editor';
    case Readonly = 'readonly';

    /** Column letter in the capability matrix */
    public function letter(): string
    {
        return match ($this) {
            self::Operator => 'o',
            self::Owner => 'O',
            self::Admin => 'A',
            self::Developer => 'D',
            self::Editor => 'E',
            self::Readonly => 'R',
        };
    }

    public function isCustomerRole(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }
}
