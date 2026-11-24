<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Entity\Domain;
use App\Entity\WafEvent;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Demo and development only: there is no real edge traffic in the fake stack, so this writes plausible hits (deterministic for a seed) against the existing
 * domains. Same shape as real events: path without query, masked later on read, nothing of header, cookie or body.
 */
final readonly class WafEventSimulator
{
    /** [ruleId, path, method, status] */
    private const PATTERNS = [
        [942100, '/shop/search', 'GET', 403], [942100, '/wp-login.php', 'POST', 403], [941100, '/comment', 'POST', 403], [941110, '/blog/post', 'GET', 403],
        [930100, '/download', 'GET', 403], [930120, '/index.php', 'GET', 403], [932100, '/cgi-bin/status', 'GET', 403], [933100, '/upload', 'POST', 403],
        [913100, '/', 'GET', 403], [913110, '/admin', 'GET', 403], [920270, '/', 'GET', 400], [920350, '/', 'GET', 403], [931100, '/redirect', 'GET', 403],
        [949110, '/xmlrpc.php', 'POST', 403], [920420, '/api/v1/items', 'POST', 403],
    ];
    /** [address, country] */
    private const SOURCES = [
        ['203.0.113.7', 'DE'], ['203.0.113.58', 'DE'], ['198.51.100.23', 'NL'], ['198.51.100.99', 'FR'], ['192.0.2.41', 'US'], ['192.0.2.200', 'US'],
        ['203.0.113.140', 'RU'], ['198.51.100.7', 'CN'], ['192.0.2.77', 'BR'], ['2001:db8:100::5', 'VN'], ['2001:db8:200::17', 'IN'], ['203.0.113.222', 'UA'],
    ];

    public function __construct(private EntityManagerInterface $em, private WafSites $sites)
    {
    }

    /**
     * @return int number of events written
     */
    public function run(int $perDomain = 200, int $days = 7, int $seed = 1, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        mt_srand($seed);
        // the summary shows whole day buckets ending with today: nothing may be older than the first bucket
        $window = $days > 1 ? $now->getTimestamp() - ((intdiv($now->getTimestamp(), 86400) + 1) * 86400 - $days * 86400) : $days * 86400;
        $written = 0;
        /** @var Domain $domain */
        foreach ($this->em->getRepository(Domain::class)->findBy([], ['hostname' => 'ASC']) as $domain) {
            $environment = $domain->getEnvironment();
            $mode = $this->sites->effective($domain)['mode'];
            if ($mode === 'off') {
                continue;
            }
            for ($i = 0; $i < $perDomain; ++$i) {
                // more hits recently than long ago
                $u = mt_rand(0, 10000) / 10000;
                $age = (int) ($u * $u * ($window - 1));
                [$rule, $path, $method, $status] = self::PATTERNS[mt_rand(0, count(self::PATTERNS) - 1)];
                [$ip, $country] = self::SOURCES[mt_rand(0, count(self::SOURCES) - 1)];
                $action = $mode === 'block' ? (mt_rand(0, 14) === 0 ? 'detected' : 'blocked') : 'detected';
                $this->em->persist(new WafEvent(
                    $now->getTimestamp() - $age, $domain->getId(), $environment->getId(), (string) $domain->subscriptionId(), $domain->customerId(), $domain->projectId(),
                    $rule, WafEvents::messageKey($rule), RuleCatalog::severity($rule), RuleCatalog::category($rule), $action, $path, $method,
                    $action === 'blocked' ? $status : 200, $ip, $country,
                ));
                ++$written;
            }
        }
        $this->em->flush();

        return $written;
    }
}
