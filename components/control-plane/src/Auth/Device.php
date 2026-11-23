<?php

declare(strict_types=1);

namespace App\Auth;

/** A readable device label from the User-Agent (`SessionDevice`): browser, operating system, both best effort. */
final class Device
{
    /** @return array{browser: string|null, os: string|null, label: string|null} */
    public static function describe(?string $userAgent): array
    {
        $ua = (string) $userAgent;
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/'), str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            str_contains($ua, 'curl/') => 'curl',
            $ua !== '' => 'Other',
            default => null,
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS X'), str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return ['browser' => $browser, 'os' => $os, 'label' => $browser === null ? null : $browser.($os === null ? '' : ' / '.$os)];
    }
}
