<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Billing profile of a customer: company name, postal address, billing e-mail, VAT ID (USt-IdNr.). All optional.
 * `billing_customers` remembers whether the last sync of the profile to the provider worked (shown in the billing status).
 * Only nullable columns are added, so the migration is safe on SQLite (dev) and PostgreSQL.
 */
final class Version20261231000100 extends AbstractMigration
{
    private const CUSTOMER_COLUMNS = ['company_name' => 160, 'address_line1' => 160, 'address_line2' => 160, 'postal_code' => 20, 'city' => 100, 'region' => 100, 'country' => 2, 'vat_id' => 32, 'billing_email' => 255];

    public function getDescription(): string
    {
        return 'customers: billing address, VAT ID, billing e-mail; billing_customers: profile sync state';
    }

    public function up(Schema $schema): void
    {
        $customers = $schema->getTable('customers');
        foreach (self::CUSTOMER_COLUMNS as $name => $length) {
            $customers->addColumn($name, 'string', ['length' => $length, 'notnull' => false]);
        }
        $billing = $schema->getTable('billing_customers');
        $billing->addColumn('profile_sync_state', 'string', ['length' => 10, 'notnull' => false]);
        $billing->addColumn('profile_sync_error', 'string', ['length' => 60, 'notnull' => false]);
        $billing->addColumn('profile_synced_at', 'datetime_immutable', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::CUSTOMER_COLUMNS) as $name) {
            $schema->getTable('customers')->dropColumn($name);
        }
        foreach (['profile_sync_state', 'profile_sync_error', 'profile_synced_at'] as $name) {
            $schema->getTable('billing_customers')->dropColumn($name);
        }
    }
}
