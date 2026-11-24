<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Entity\IpsDecision;
use Doctrine\ORM\EntityManagerInterface;

/** Demo and development only: plausible bans (countries, ASN, origin local/community, a few manual) without touching any engine; deterministic for a seed. */
final readonly class IpsSimulator
{
    private const COUNTRIES = [['CN', 4134], ['RU', 12389], ['US', 14061], ['BR', 28573], ['VN', 45899], ['IN', 55836], ['DE', 24940], ['NL', 14061], ['UA', 15895], ['FR', 16276], ['ID', 7713], ['TR', 9121]];

    public function __construct(private EntityManagerInterface $em, private IpsEngine $engine)
    {
    }

    /** @return int number of bans written */
    public function run(int $count = 80, int $days = 7, int $seed = 1, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        mt_srand($seed);
        $scenarios = array_column($this->engine->scenarios(), 'id');
        for ($i = 0; $i < $count; ++$i) {
            $u = mt_rand(0, 10000) / 10000;
            $created = $now->modify('-'.(int) ($u * $u * $days * 86400).' seconds');
            [$country, $asn] = self::COUNTRIES[mt_rand(0, count(self::COUNTRIES) - 1)];
            $target = mt_rand(0, 9) === 0 ? sprintf('2001:db8:%x::%x', mt_rand(1, 0xfff), mt_rand(1, 0xfff)) : sprintf('198.%d.%d.%d', 18 + mt_rand(0, 1), mt_rand(0, 255), mt_rand(1, 254));
            $origin = ['local', 'local', 'community', 'community', 'community', 'manual', 'console'][mt_rand(0, 6)];
            $scenario = $origin === 'local' ? $scenarios[mt_rand(0, count($scenarios) - 1)] : ($origin === 'community' ? 'community-blocklist' : null);
            $this->em->persist(new IpsDecision(
                $target, $origin, $scenario, $origin === 'manual' ? 'demo' : null, null, $created->modify('+'.[3600, 14400, 86400, 604800][mt_rand(0, 3)].' seconds'),
                $country, $asn, $origin === 'manual' ? 'admin@example.test' : null, true, [], $created,
            ));
        }
        $this->em->flush();

        return $count;
    }
}
