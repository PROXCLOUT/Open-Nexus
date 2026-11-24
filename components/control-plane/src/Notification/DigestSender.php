<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\User;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One summary mail per user with a digest (`NotificationSettings.digest`): unread notifications below `critical` since the last digest.
 * Run `nexus:notifications:digest` every 15 minutes; a user is served once per due time (daily at `at`, weekly additionally on `weekday`).
 */
final readonly class DigestSender
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationFeed $feed,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private Settings $settings,
        private ClockInterface $clock,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $baseUri,
    ) {
    }

    /** @return int mails sent */
    public function run(): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $sent = 0;
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            $prefs = NotificationSettings::from($user->getNotificationSettings());
            if ($prefs['digest']['frequency'] === 'off' || !$prefs['email']['enabled'] || !$this->due($user, $prefs, $now)) {
                continue;
            }
            $since = $this->settings->get('notification.digest.last.'.$user->getId());
            $items = array_values(array_filter(
                $this->feed->for($user, true),
                static fn (array $n) => $n['severity'] !== 'critical' && NotificationSettings::wants($prefs, $n['category'], 'email') && ($since === null || $n['createdAt'] > $since),
            ));
            $this->settings->set('notification.digest.last.'.$user->getId(), $now->format('Y-m-d\TH:i:s\Z'));
            if ($items === []) {
                continue;
            }
            $this->mailer->send($this->mail($user, $items));
            ++$sent;
        }

        return $sent;
    }

    /** @param array{digest: array{frequency: string, at: string, weekday: int}, quietHours: array{timezone: string}|null} $prefs */
    private function due(User $user, array $prefs, \DateTimeImmutable $now): bool
    {
        $local = $now->setTimezone(new \DateTimeZone($prefs['quietHours']['timezone'] ?? 'UTC'));
        if ($prefs['digest']['frequency'] === 'weekly' && (int) $local->format('N') !== $prefs['digest']['weekday']) {
            return false;
        }
        $slot = $local->setTime((int) substr($prefs['digest']['at'], 0, 2), (int) substr($prefs['digest']['at'], 3, 2));
        if ($local < $slot) {
            return false;
        }
        $last = $this->settings->get('notification.digest.last.'.$user->getId());

        return $last === null || new \DateTimeImmutable($last) < $slot;
    }

    /** @param list<array<string, mixed>> $items */
    private function mail(User $user, array $items): Email
    {
        $locale = $user->getLocale();
        $t = fn (string $id, array $p = []): string => $this->translator->trans($id, $p, 'messages', $locale);
        $lines = [];
        foreach ($items as $n) {
            $id = 'notification.'.$n['key'].'.subject';
            $title = $this->translator->trans($id, array_combine(array_map(static fn (string $k) => '{'.$k.'}', array_keys($n['params'])), array_map(static fn (mixed $v) => is_scalar($v) ? (string) $v : '', $n['params'])), 'messages', $locale);
            $lines[] = '- ['.$t('notification.mail.severity.'.$n['severity']).'] '.($title === $id ? $n['key'] : $title).($n['link'] ? ' ('.rtrim($this->baseUri, '/').$n['link'].')' : '');
        }
        $text = $t('notification.mail.greeting', ['{name}' => $user->getName()])."\n\n".$t('notification.digest.intro', ['{count}' => (string) count($items)])."\n\n".implode("\n", $lines)."\n\n-- \n".$t('notification.mail.footer')."\n";

        return (new Email())->from(new Address($this->from, 'OpenNexus'))->to(new Address($user->getEmail(), $user->getName()))
            ->subject($t('notification.digest.subject', ['{count}' => (string) count($items)]))->text($text);
    }
}
