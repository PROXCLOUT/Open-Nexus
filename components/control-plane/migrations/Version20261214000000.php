<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Billing connector (Q16): `billing_prices`, `billing_customers`, `billing_subscriptions`, `billing_events`, `billing_checkouts`. */
final class Version20261214000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'billing_prices, billing_customers, billing_subscriptions, billing_events, billing_checkouts';
    }

    public function up(Schema $schema): void
    {
        $p = $schema->createTable('billing_prices');
        $p->addColumn('id', 'string', ['length' => 26]);
        $p->addColumn('trial_days', 'integer');
        $p->addColumn('status', 'string', ['length' => 20]);
        $p->addColumn('amount', 'integer', ['notnull' => false]);
        $p->addColumn('currency', 'string', ['length' => 3, 'notnull' => false]);
        $p->addColumn('provider_product_id', 'string', ['length' => 80, 'notnull' => false]);
        $p->addColumn('synced_at', 'datetime_immutable', ['notnull' => false]);
        $p->addColumn('plan_id', 'string', ['length' => 26]);
        $p->addColumn('billing_interval', 'string', ['length' => 5]);
        $p->addColumn('provider_price_id', 'string', ['length' => 80]);
        $p->setPrimaryKey(['id']);
        $p->addUniqueIndex(['plan_id', 'billing_interval']);

        $c = $schema->createTable('billing_customers');
        $c->addColumn('payment_method', 'json', ['notnull' => false]);
        $c->addColumn('payment_synced_at', 'datetime_immutable', ['notnull' => false]);
        $c->addColumn('customer_id', 'string', ['length' => 26]);
        $c->addColumn('provider_customer_id', 'string', ['length' => 80]);
        $c->setPrimaryKey(['customer_id']);
        $c->addUniqueIndex(['provider_customer_id']);

        $s = $schema->createTable('billing_subscriptions');
        $s->addColumn('status', 'string', ['length' => 12]);
        $s->addColumn('billing_interval', 'string', ['length' => 5, 'notnull' => false]);
        $s->addColumn('amount', 'integer', ['notnull' => false]);
        $s->addColumn('currency', 'string', ['length' => 3, 'notnull' => false]);
        $s->addColumn('provider_price_id', 'string', ['length' => 80, 'notnull' => false]);
        $s->addColumn('trial_ends_at', 'datetime_immutable', ['notnull' => false]);
        $s->addColumn('current_period_end', 'datetime_immutable', ['notnull' => false]);
        $s->addColumn('cancel_at_period_end', 'boolean');
        $s->addColumn('past_due_since', 'datetime_immutable', ['notnull' => false]);
        $s->addColumn('grace_ends_at', 'datetime_immutable', ['notnull' => false]);
        $s->addColumn('suspended_for_nonpayment', 'boolean');
        $s->addColumn('last_verified_at', 'datetime_immutable', ['notnull' => false]);
        $s->addColumn('last_verified_by', 'string', ['length' => 16, 'notnull' => false]);
        $s->addColumn('event_version', 'integer');
        $s->addColumn('reminders_sent', 'json');
        $s->addColumn('grace_notice_sent', 'boolean');
        $s->addColumn('subscription_id', 'string', ['length' => 26]);
        $s->addColumn('customer_id', 'string', ['length' => 26]);
        $s->addColumn('provider_subscription_id', 'string', ['length' => 80]);
        $s->setPrimaryKey(['subscription_id']);
        $s->addIndex(['customer_id']);
        $s->addUniqueIndex(['provider_subscription_id']);

        $e = $schema->createTable('billing_events');
        $e->addColumn('status', 'string', ['length' => 16]);
        $e->addColumn('processed_at', 'datetime_immutable', ['notnull' => false]);
        $e->addColumn('error_code', 'string', ['length' => 80, 'notnull' => false]);
        $e->addColumn('received_at', 'datetime_immutable');
        $e->addColumn('id', 'string', ['length' => 80]);
        $e->addColumn('type', 'string', ['length' => 80]);
        $e->setPrimaryKey(['id']);
        $e->addIndex(['received_at']);

        $k = $schema->createTable('billing_checkouts');
        $k->addColumn('id', 'string', ['length' => 26]);
        $k->addColumn('status', 'string', ['length' => 24]);
        $k->addColumn('provider_session_id', 'string', ['length' => 80, 'notnull' => false]);
        $k->addColumn('created_at', 'datetime_immutable');
        $k->addColumn('customer_id', 'string', ['length' => 26]);
        $k->addColumn('plan_id', 'string', ['length' => 26]);
        $k->addColumn('billing_interval', 'string', ['length' => 5]);
        $k->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $k->addColumn('subscription_name', 'string', ['length' => 60, 'notnull' => false]);
        $k->addColumn('expires_at', 'datetime_immutable');
        $k->setPrimaryKey(['id']);
        $k->addIndex(['customer_id', 'status']);
    }

    public function down(Schema $schema): void
    {
        foreach (['billing_checkouts', 'billing_events', 'billing_subscriptions', 'billing_customers', 'billing_prices'] as $table) {
            $schema->dropTable($table);
        }
    }
}
