<?php

declare(strict_types=1);

namespace App\Console;

use App\Update\Channel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('nexus:dev:sign-feed', 'Refresh generatedAt and sign fixtures/update-feed/*.json with the DEV key (dev only)')]
final readonly class SignFeedCommand
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/update-feed')]
        private string $dir,
        /** Private dev key: gitignored, created on first run; only the public key is committed */
        #[Autowire('%kernel.project_dir%/var/dev-update.key')]
        private string $keyFile,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->environment === 'prod') {
            $io->error('Dev signing key; never use in production.');

            return 1;
        }

        if (!is_file($this->keyFile)) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
            openssl_pkey_export($key, $pem);
            is_dir(dirname($this->keyFile)) || mkdir(dirname($this->keyFile), 0775, true);
            file_put_contents($this->keyFile, $pem);
            chmod($this->keyFile, 0600);
            file_put_contents($this->dir.'/dev-update.pub', openssl_pkey_get_details($key)['key']);
            $io->note('Created a new dev key pair (public key: fixtures/update-feed/dev-update.pub).');
        }

        $key = openssl_pkey_get_private(file_get_contents($this->keyFile));
        foreach (Channel::cases() as $channel) {
            $file = "{$this->dir}/{$channel->value}.json";
            $feed = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $feed['generatedAt'] = gmdate('Y-m-d\TH:i:s\Z'); // keeps dev checkouts inside NEXUS_UPDATE_MAX_AGE_DAYS
            $json = json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            file_put_contents($file, $json);
            openssl_sign($json, $signature, $key, 0);
            file_put_contents($file.'.sig', base64_encode($signature)."\n");
            $io->writeln("signed {$channel->value}.json");
        }

        return 0;
    }
}
