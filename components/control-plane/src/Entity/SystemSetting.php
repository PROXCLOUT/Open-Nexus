<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'system_settings')]
class SystemSetting
{
    public function __construct(
        #[ORM\Id, ORM\Column(name: 'name', length: 100)]
        private string $name,
        #[ORM\Column(type: 'text')]
        private string $value,
    ) {
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = $value;
    }
}
