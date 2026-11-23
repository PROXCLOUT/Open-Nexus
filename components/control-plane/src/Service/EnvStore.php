<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Entity\EnvVar;
use App\Entity\Service;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/** Environment of services: user variables (secrets write-only, stored encrypted) and variables the system manages. */
final readonly class EnvStore
{
    public const KEY_PATTERN = '/^[A-Z_][A-Z0-9_]{0,127}$/';

    public function __construct(private EntityManagerInterface $em, private Secrets $secrets)
    {
    }

    /** @return list<EnvVar> sorted by key */
    public function list(Service $service): array
    {
        return $this->em->getRepository(EnvVar::class)->findBy(['service' => $service], ['name' => 'ASC']);
    }

    /**
     * Applies `set` (upsert) and `unset`; managed variables cannot be touched.
     *
     * @param list<array{key: string, value: string, secret: bool}> $set
     * @param list<string>                                           $unset
     *
     * @return list<string> changed keys
     *
     * @throws ProblemException 422 validation.failed
     */
    public function patch(Service $service, array $set, array $unset): array
    {
        $existing = [];
        foreach ($this->list($service) as $var) {
            $existing[$var->getName()] = $var;
        }
        $changed = [];
        foreach ($set as $item) {
            ($existing[$item['key']] ?? null)?->isManaged() === true && throw ProblemException::invalid('set.'.$item['key'], 'managed by the system');
            $value = $item['secret'] ? $this->secrets->encrypt($item['value']) : $item['value'];
            if (isset($existing[$item['key']])) {
                $existing[$item['key']]->set($value, $item['secret']);
            } else {
                $this->em->persist($existing[$item['key']] = new EnvVar($service, $item['key'], $value, $item['secret']));
            }
            $changed[] = $item['key'];
        }
        foreach ($unset as $key) {
            if (!isset($existing[$key])) {
                continue;
            }
            $existing[$key]->isManaged() && throw ProblemException::invalid('unset.'.$key, 'managed by the system');
            $this->em->remove($existing[$key]);
            $changed[] = $key;
        }
        $changed === [] || $service->setEnvDirty(true);
        $this->em->flush();

        return array_values(array_unique($changed));
    }

    /** Creates or updates a variable the system maintains. */
    public function setManaged(Service $service, string $key, string $value, bool $secret): void
    {
        $stored = $secret ? $this->secrets->encrypt($value) : $value;
        $var = $this->em->getRepository(EnvVar::class)->findOneBy(['service' => $service, 'name' => $key]);
        if ($var === null) {
            $this->em->persist(new EnvVar($service, $key, $stored, $secret, true));
        } else {
            $var->set($stored, $secret);
        }
    }

    /** @return array<string, string> own variables with secrets decrypted */
    public function plain(Service $service): array
    {
        $env = [];
        foreach ($this->list($service) as $var) {
            $env[$var->getName()] = $var->isSecret() ? $this->secrets->decrypt($var->getValue()) : $var->getValue();
        }

        return $env;
    }

    /**
     * What nexusd receives with `workload.deploy`: the service's own variables plus the connection of every database
     * of the subscription as `DB_<NAME>_HOST|PORT|NAME|USER|PASSWORD`.
     *
     * @return array<string, string>
     */
    public function forDeploy(Service $service): array
    {
        $env = $this->plain($service);
        foreach ($this->em->getRepository(Service::class)->findBy(['subscription' => $service->getSubscription(), 'kind' => 'database']) as $database) {
            if ($database->getId() === $service->getId()) {
                continue;
            }
            $prefix = 'DB_'.strtoupper(str_replace('-', '_', $database->getName())).'_';
            foreach ($this->plain($database) as $key => $value) {
                $env[$prefix.substr($key, 3)] = $value; // DB_HOST → DB_<NAME>_HOST
            }
        }

        return $env;
    }

    /** Variable name of a catalog input that holds a secret */
    public static function catalogKey(string $input): string
    {
        return 'CATALOG_'.strtoupper(preg_replace('/([a-z])([A-Z])/', '$1_$2', $input));
    }
}
