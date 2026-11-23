<?php

declare(strict_types=1);

namespace App\System;

use App\Entity\SystemSetting;
use Doctrine\ORM\EntityManagerInterface;

final readonly class Settings
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function get(string $name, ?string $default = null): ?string
    {
        return $this->em->find(SystemSetting::class, $name)?->getValue() ?? $default;
    }

    public function set(string $name, string $value): void
    {
        $setting = $this->em->find(SystemSetting::class, $name);
        if ($setting === null) {
            $this->em->persist(new SystemSetting($name, $value));
        } else {
            $setting->setValue($value);
        }
        $this->em->flush();
    }

    /** @return array<mixed>|null */
    public function getJson(string $name): ?array
    {
        $raw = $this->get($name);

        return $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function setJson(string $name, mixed $value): void
    {
        $this->set($name, json_encode($value, JSON_THROW_ON_ERROR));
    }
}
