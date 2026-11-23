<?php

declare(strict_types=1);

namespace App\Notification\Delivery;

use App\Entity\Notification;
use App\Entity\User;
use App\Notification\NotificationSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Renders a notification as plain text plus a small HTML part in the recipient's language.
 * Texts come from translations/messages.*.yaml: notification.<key>.subject and .body ({param} placeholders),
 * unknown keys fall back to notification.generic.*.
 */
final readonly class NotificationMail
{
    public function __construct(
        private TranslatorInterface $translator,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $baseUri,
    ) {
    }

    public function build(Notification $notification, User $user): Email
    {
        $locale = $user->getLocale();
        $params = $this->placeholders($notification, $user);
        $text = fn (string $id, array $extra = []): string => $this->translator->trans($id, $params + $extra, 'messages', $locale);

        $known = $this->translator->trans($id = 'notification.'.$notification->getKey().'.subject', [], 'messages', $locale) !== $id;
        $prefix = $known ? 'notification.'.$notification->getKey() : 'notification.generic';
        $subject = $text($prefix.'.subject', ['{key}' => $notification->getKey()]);
        $body = $text($prefix.'.body', ['{key}' => $notification->getKey()]);
        $greeting = $text('notification.mail.greeting', ['{name}' => $user->getName()]);
        $severity = $text('notification.mail.severity.'.$notification->getSeverity());
        $url = $notification->getLink() === null ? null : rtrim($this->baseUri, '/').$notification->getLink();
        $open = $text('notification.mail.open');
        $footer = $text('notification.mail.footer');

        $plain = $greeting."\n\n".$body."\n".($url === null ? '' : "\n{$open}: {$url}\n")."\n-- \n{$footer}\n";
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="'.$e($locale).'"><body style="font-family:sans-serif;color:#222;max-width:36rem">'
            .'<p style="color:#666;font-size:.85em">'.$e($severity).'</p>'
            .'<h1 style="font-size:1.2em">'.$e($subject).'</h1>'
            .'<p>'.$e($greeting).'</p><p>'.nl2br($e($body)).'</p>'
            .($url === null ? '' : '<p><a href="'.$e($url).'">'.$e($open).'</a></p>')
            .'<hr><p style="color:#666;font-size:.85em">'.$e($footer).'</p></body></html>';

        $email = (new Email())
            ->from(new Address($this->from, 'OpenNexus'))
            ->to(new Address($user->getEmail(), $user->getName()))
            ->subject($subject)
            ->text($plain)
            ->html($html);
        $email->getHeaders()->addTextHeader('X-Nexus-Notification', $notification->getKey());

        return $email;
    }

    /** @return array<string, string> */
    private function placeholders(Notification $notification, User $user): array
    {
        $zone = new \DateTimeZone(NotificationSettings::from($user->getNotificationSettings())['quietHours']['timezone'] ?? 'UTC');
        $result = [];
        foreach ($notification->getParams() as $name => $value) {
            if ($name === 'start' && is_string($value)) { // timestamps are shown in the recipient's time zone
                try {
                    $value = (new \DateTimeImmutable($value))->setTimezone($zone)->format('Y-m-d H:i T');
                } catch (\Exception) {
                }
            }
            if (is_scalar($value)) {
                $result['{'.$name.'}'] = (string) $value;
            }
        }

        return $result;
    }
}
