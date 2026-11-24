<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Software update centre, vulnerabilities and bulk operations (Q14): `vulnerabilities`, `vulnerability_findings`, `jobs.parent_job_id`, `policy_exceptions.cve_id`. */
final class Version20261212000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'vulnerabilities, vulnerability_findings, jobs.parent_job_id, policy_exceptions.cve_id';
    }

    public function up(Schema $schema): void
    {
        $v = $schema->createTable('vulnerabilities');
        $v->addColumn('id', 'string', ['length' => 40]);
        $v->addColumn('aliases', 'json');
        $v->addColumn('title', 'string', ['length' => 500]);
        $v->addColumn('description', 'text');
        $v->addColumn('severity', 'string', ['length' => 10]);
        $v->addColumn('cvss', 'json', ['notnull' => false]);
        $v->addColumn('components', 'json');
        $v->addColumn('links', 'json');
        $v->addColumn('published_at', 'datetime_immutable', ['notnull' => false]);
        $v->addColumn('modified_at', 'datetime_immutable', ['notnull' => false]);
        $v->addColumn('kev', 'boolean');
        $v->addColumn('kev_due_date', 'datetime_immutable', ['notnull' => false]);
        $v->addColumn('epss', 'float', ['notnull' => false]);
        $v->addColumn('epss_percentile', 'float', ['notnull' => false]);
        $v->addColumn('sources', 'json');
        $v->setPrimaryKey(['id']);
        $v->addIndex(['severity']);

        $f = $schema->createTable('vulnerability_findings');
        $f->addColumn('id', 'string', ['length' => 26]);
        $f->addColumn('status', 'string', ['length' => 12]);
        $f->addColumn('mitigation', 'json', ['notnull' => false]);
        $f->addColumn('exception_id', 'string', ['length' => 26, 'notnull' => false]);
        $f->addColumn('first_seen_at', 'datetime_immutable');
        $f->addColumn('fixed_at', 'datetime_immutable', ['notnull' => false]);
        $f->addColumn('notified', 'boolean');
        $f->addColumn('cve_id', 'string', ['length' => 40]);
        $f->addColumn('resource_type', 'string', ['length' => 20]);
        $f->addColumn('resource_id', 'string', ['length' => 40]);
        $f->addColumn('resource_name', 'string', ['length' => 255, 'notnull' => false]);
        $f->addColumn('customer_id', 'string', ['length' => 26, 'notnull' => false]);
        $f->addColumn('subscription_id', 'string', ['length' => 26, 'notnull' => false]);
        $f->addColumn('project_id', 'string', ['length' => 26, 'notnull' => false]);
        $f->addColumn('environment_id', 'string', ['length' => 26, 'notnull' => false]);
        $f->addColumn('component', 'string', ['length' => 120]);
        $f->addColumn('ecosystem', 'string', ['length' => 20]);
        $f->addColumn('installed_version', 'string', ['length' => 80]);
        $f->addColumn('fixed_version', 'string', ['length' => 80, 'notnull' => false]);
        $f->addColumn('severity', 'string', ['length' => 20]);
        $f->setPrimaryKey(['id']);
        $f->addIndex(['cve_id', 'status']);
        $f->addIndex(['subscription_id']);
        $f->addUniqueIndex(['cve_id', 'resource_type', 'resource_id', 'component']);

        $schema->getTable('jobs')->addColumn('parent_job_id', 'string', ['length' => 26, 'notnull' => false]);
        $schema->getTable('jobs')->addIndex(['parent_job_id']);
        $schema->getTable('policy_exceptions')->addColumn('cve_id', 'string', ['length' => 40, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('vulnerability_findings');
        $schema->dropTable('vulnerabilities');
        $schema->getTable('jobs')->dropColumn('parent_job_id');
        $schema->getTable('policy_exceptions')->dropColumn('cve_id');
    }
}
