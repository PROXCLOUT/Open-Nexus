<?php

declare(strict_types=1);

namespace App\Auth;

/** A WebAuthn response that does not verify; the message names the failed check (for the login history), never reaches the client. */
final class WebAuthnException extends \RuntimeException
{
}
