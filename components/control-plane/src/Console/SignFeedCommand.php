<?php

declare(strict_types=1);

namespace App\Console;

use App\Update\Channel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Dev only. Reads the unsigned `fixtures/update-feed/<channel>.json` (tracked), stamps a fresh `generatedAt` and writes the
 * signed result to `var/update-feed/` (gitignored), so running the dev stack never touches tracked files.
 */
#[AsCommand('nexus:dev:sign-feed', 'Sign fixtures/update-feed/*.json with the DEV key into var/update-feed/ (dev only)')]
final readonly class SignFeedCommand
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/update-feed')]
        private string $source,
        #[Autowire('%kernel.project_dir%/var/update-feed')]
        private string $target,
        /** Private dev key, gitignored, created on first run */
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

        is_dir($this->target) || mkdir($this->target, 0775, true);
        if (!is_file($this->keyFile)) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
            openssl_pkey_export($key, $pem);
            file_put_contents($this->keyFile, $pem);
            chmod($this->keyFile, 0600);
        }
        $key = openssl_pkey_get_private(file_get_contents($this->keyFile));
        file_put_contents($this->target.'/dev-update.pub', openssl_pkey_get_details($key)['key']); // NEXUS_UPDATE_PUBKEY in .env.dev

        foreach (Channel::cases() as $channel) {
            $feed = json_decode(file_get_contents("{$this->source}/{$channel->value}.json"), true, flags: JSON_THROW_ON_ERROR);
            $feed['generatedAt'] = gmdate('Y-m-d\TH:i:s\Z'); // keeps dev checkouts inside NEXUS_UPDATE_MAX_AGE_DAYS
            $json = json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            file_put_contents("{$this->target}/{$channel->value}.json", $json);
            openssl_sign($json, $signature, $key, 0);
            file_put_contents("{$this->target}/{$channel->value}.json.sig", base64_encode($signature)."\n");
            $io->writeln("signed {$channel->value}.json");
        }

        // The vulnerability feed (OSV format, contracts/vulnerability-feed.md) travels the same way
        $vulnerabilities = dirname($this->source).'/vulnerability-feed/vulnerabilities.json';
        if (is_file($vulnerabilities)) {
            $feed = json_decode(file_get_contents($vulnerabilities), true, flags: JSON_THROW_ON_ERROR);
            $feed['generatedAt'] = gmdate('Y-m-d\TH:i:s\Z');
            $json = json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            file_put_contents("{$this->target}/vulnerabilities.json", $json);
            openssl_sign($json, $signature, $key, 0);
            file_put_contents("{$this->target}/vulnerabilities.json.sig", base64_encode($signature)."\n");
            $io->writeln('signed vulnerabilities.json');
        }

        return 0;
    }
}
