<?php

declare(strict_types=1);

namespace App\Console;

use App\Security\UserFactory;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:user:create', 'Create a user')]
final readonly class CreateUserCommand
{
    public function __construct(private UserFactory $users)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument] string $email,
        #[Argument] string $name,
        #[Option('Platform operator (system.read, system.update)')] bool $operator = false,
        #[Option] string $locale = 'de',
        #[Option('Password; prompted when omitted (dev only: visible in shell history)')] ?string $password = null,
        #[Option('Read the password from the first line of standard input (installation scripts: never on a command line)')] bool $passwordStdin = false,
    ): int {
        if ($passwordStdin) {
            $line = fgets(\STDIN);
            $password = $line === false ? null : rtrim($line, "\r\n");
        }
        $password ??= $io->askHidden('Password');
        if ($password === null || $password === '') {
            $io->error('Password must not be empty.');

            return 1;
        }

        $this->users->create($email, $name, $password, $locale, $operator);
        $io->success("User {$email} created.");

        return 0;
    }
}
