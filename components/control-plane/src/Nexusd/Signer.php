<?php

declare(strict_types=1);

namespace App\Nexusd;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/** The control plane's Ed25519 identity: signs requests to every node and is the key nodes trust. */
final class Signer
{
    private ?\OpenSSLAsymmetricKey $key = null;

    /** @param string $keyPath PKCS#8 PEM private key, absolute or relative to the project */
    public function __construct(
        #[Autowire('%env(NEXUSD_KEY)%')]
        private readonly string $keyPath,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** @return string Base64 signature */
    public function sign(string $message): string
    {
        openssl_sign($message, $signature, $this->key(), 0);

        return base64_encode($signature);
    }

    /** SPKI PEM: handed to workers for their `trusted_keys` */
    public function publicKey(): string
    {
        return openssl_pkey_get_details($this->key())['key'];
    }

    private function key(): \OpenSSLAsymmetricKey
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $pem = @file_get_contents(Path::makeAbsolute($this->keyPath, $this->projectDir));
        $key = $pem === false ? false : openssl_pkey_get_private($pem);

        return $this->key = $key ?: throw new NexusdException('nexusd.key_missing');
    }
}
