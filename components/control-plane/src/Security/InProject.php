<?php

declare(strict_types=1);

namespace App\Security;

/** A scoped resource that belongs to a project (environments, services, domains, backups): jobs and audit carry the project id. */
interface InProject extends Scoped
{
    public function projectId(): string;
}
