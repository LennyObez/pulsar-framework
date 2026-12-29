<?php

declare(strict_types=1);

use Pulsar\Database\ConnectionInterface;
use Pulsar\Database\Migration\MigrationInterface;
use Pulsar\Database\Schema\IndexColumn;
use Pulsar\Database\Schema\IndexOperations;
use Pulsar\Extension\Cms\Migration\CmsDdl;

return new class implements MigrationInterface {
    public function up(ConnectionInterface $connection): void
    {
        $driver = $connection->driver();
        $indexes = new IndexOperations($connection);

        $connection->execute(CmsDdl::adapt(<<<'SQL'
            CREATE TABLE IF NOT EXISTS cms_redirects (
                id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(36) DEFAULT NULL,
                from_path VARCHAR(2000) NOT NULL,
                to_path VARCHAR(2000) NOT NULL,
                status_code INTEGER NOT NULL DEFAULT 301,
                locale VARCHAR(5) DEFAULT NULL,
                hits BIGINT NOT NULL DEFAULT 0,
                last_hit_at TIMESTAMPTZ DEFAULT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                created_by VARCHAR(36) NOT NULL,
                reason VARCHAR(500) NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_redirect_status_code CHECK (status_code IN (301, 308))
            )
            SQL, $driver));

        $indexes->ensure(
            'cms_redirects',
            'uq_redirect_from_locale_tenant',
            [
                IndexColumn::long('from_path'),
                IndexColumn::nullAs('locale', ''),
                IndexColumn::nullAs('tenant_id', '00000000-0000-0000-0000-000000000000'),
            ],
            unique: true,
        );
    }

    public function down(ConnectionInterface $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS cms_redirects');
    }
};
