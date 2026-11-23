<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\AuditCheckpoint;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * Signed checkpoints of the audit chain: `{seq, hash, at, keyId}` signed with an Ed25519 key (`NEXUS_AUDIT_KEY`, PKCS#8 PEM). A checkpoint pins the
 * chain: whoever rewrites events below it cannot recompute a matching signature without the key. The key belongs on a separate key store (tier 1: key
 * management); a file is the minimum. In dev and test a key is generated on first use; in production a missing key is an error.
 */
final class AuditCheckpoints
{
    private ?\OpenSSLAsymmetricKey $key = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditChain $chain,
        #[Autowire('%env(NEXUS_AUDIT_KEY)%')] private readonly string $keyPath,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
    ) {
    }

    /** A checkpoint of the current head (nothing new since the last one: no new checkpoint) */
    public function create(): ?AuditCheckpoint
    {
        $head = $this->chain->head();
        $last = $this->latest();
        if ($head['seq'] === 0 || $last !== null && $last->getSeq() >= $head['seq']) {
            return null;
        }
        $at = new \DateTimeImmutable();
        openssl_sign(self::payload($head['seq'], $head['hash'], $at->format('Y-m-d\TH:i:s\Z'), $this->keyId()), $signature, $this->key(), 0);
        $checkpoint = new AuditCheckpoint($head['seq'], $head['hash'], $at, $this->keyId(), base64_encode($signature));
        $this->em->persist($checkpoint);
        $this->em->flush();

        return $checkpoint;
    }

    public function latest(): ?AuditCheckpoint
    {
        return $this->em->getRepository(AuditCheckpoint::class)->findOneBy([], ['seq' => 'DESC']);
    }

    /** Whether the signature of a checkpoint is valid for the audit key */
    public function signatureValid(AuditCheckpoint $checkpoint): bool
    {
        $signature = base64_decode($checkpoint->getSignature(), true);

        return $signature !== false && $checkpoint->getKeyId() === $this->keyId()
            && openssl_verify(self::payload($checkpoint->getSeq(), $checkpoint->getHash(), $checkpoint->getAt()->format('Y-m-d\TH:i:s\Z'), $checkpoint->getKeyId()), $signature, $this->publicKey(), 0) === 1;
    }

    public function keyId(): string
    {
        return 'ak_'.substr(hash('sha256', $this->publicKey()), 0, 12);
    }

    /** SPKI PEM: what an auditor needs to check the checkpoints */
    public function publicKey(): string
    {
        return openssl_pkey_get_details($this->key())['key'];
    }

    private static function payload(int $seq, string $hash, string $at, string $keyId): string
    {
        return Canonical::json(['seq' => $seq, 'hash' => $hash, 'at' => $at, 'keyId' => $keyId]);
    }

    private function key(): \OpenSSLAsymmetricKey
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $path = Path::makeAbsolute($this->keyPath !== '' ? $this->keyPath : 'var/audit.key', $this->projectDir);
        if (!is_file($path)) {
            $this->environment === 'prod' && throw new \RuntimeException('NEXUS_AUDIT_KEY: no audit signing key at '.$path);
            is_dir(dirname($path)) || mkdir(dirname($path), 0o775, true);
            openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]), $pem);
            file_put_contents($path, $pem);
            chmod($path, 0o600);
        }
        $key = openssl_pkey_get_private((string) file_get_contents($path));

        return $this->key = $key ?: throw new \RuntimeException('NEXUS_AUDIT_KEY: the file must hold an Ed25519 private key (PKCS#8 PEM)');
    }
}
