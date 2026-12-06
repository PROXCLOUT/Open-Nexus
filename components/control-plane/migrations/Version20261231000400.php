<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Module switches (HP-10): billing, WordPress management and the own name server are OFF on a new installation.
 * An existing installation keeps what it uses: where such a module already holds data (billing: a connector that is switched on, customers or
 * subscriptions of the provider; WordPress: managed installations; DNS: zones, providers or tunnels), `system_settings.modules` stores it as ON.
 * A default-off module without data stays off ("clearly unused"). Nothing is ever deleted, and a value the operator stored before is not overwritten.
 * On an empty database (a new installation) nothing is stored: the defaults of `App\Module\Modules::DEFAULTS` apply.
 */
final class Version20261231000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'module switches: keep default-off modules that are in use';
    }

    public function up(Schema $schema): void
    {
        // data-dependent: done in postUp, where the connection can be read
    }

    public function postUp(Schema $schema): void
    {
        if ($this->connection->fetchOne("SELECT COUNT(*) FROM system_settings WHERE name = 'modules'") > 0) {
            return;
        }
        $used = [];
        if ($this->rows('billing_customers') + $this->rows('billing_subscriptions') > 0 || $this->billingConnectorOn()) {
            $used['billing'] = true;
        }
        if ($this->rows('wordpress_installs') > 0) {
            $used['wordpress'] = true;
        }
        if ($this->rows('dns_zones') + $this->rows('dns_providers') + $this->rows('dns_tunnels') > 0) {
            $used['dns'] = true;
        }
        if ($used !== []) {
            $this->connection->insert('system_settings', ['name' => 'modules', 'value' => json_encode($used, JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM system_settings WHERE name = 'modules'");
    }

    private function rows(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    private function billingConnectorOn(): bool
    {
        $raw = $this->connection->fetchOne("SELECT value FROM system_settings WHERE name = 'billing.connector'");
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && ($data['enabled'] ?? false) === true;
    }
}
