<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Store\Stack\StackSpec;
use PHPUnit\Framework\TestCase;

/** Real host: "11.8-MariaDB" was refused by Doctrine DBAL 4 ("Invalid platform version"). */
final class StackServerVersionTest extends TestCase
{
    public function testDoctrineServerVersionHasThreePartsAndTheMariadbPrefix(): void
    {
        self::assertSame('mariadb-11.8.0', StackSpec::doctrineServerVersion('mariadb', '11.8'));
        self::assertSame('mariadb-10.11.6', StackSpec::doctrineServerVersion('mariadb', '10.11.6'));
        self::assertSame('8.0.0', StackSpec::doctrineServerVersion('mysql', '8.0'));
        self::assertSame('16.0.0', StackSpec::doctrineServerVersion('postgres', '16'));
        $url = StackSpec::render(['engine' => 'mariadb', 'format' => 'mysql://{user}:{password}@{host}:{port}/{db}?serverVersion={serverversion}'], ['username' => 'u', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'd'], 'p@ss', '11.8');
        self::assertSame('mysql://u:p%40ss@127.0.0.1:3306/d?serverVersion=mariadb-11.8.0', $url);
    }
}
