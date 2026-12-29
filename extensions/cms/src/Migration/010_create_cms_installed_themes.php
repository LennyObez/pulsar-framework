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
            CREATE TABLE IF NOT EXISTS cms_installed_themes (
                id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(36) DEFAULT NULL,
                slug VARCHAR(200) NOT NULL,
                display_name VARCHAR(500) NOT NULL,
                version VARCHAR(50) NOT NULL,
                description TEXT DEFAULT NULL,
                author_name VARCHAR(200) DEFAULT NULL,
                author_url VARCHAR(500) DEFAULT NULL,
                license VARCHAR(100) DEFAULT NULL,
                manifest_hash VARCHAR(128) NOT NULL,
                package_hash VARCHAR(128) NOT NULL,
                provenance_verified BOOLEAN NOT NULL DEFAULT false,
                signature_verified BOOLEAN NOT NULL DEFAULT false,
                is_active BOOLEAN NOT NULL DEFAULT false,
                storage_path VARCHAR(500) NOT NULL,
                installed_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                installed_by VARCHAR(36) NOT NULL,
                activated_at TIMESTAMPTZ DEFAULT NULL,
                activated_by VARCHAR(36) DEFAULT NULL,
                deactivated_at TIMESTAMPTZ DEFAULT NULL,
                deleted_at TIMESTAMPTZ DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL, $driver));

        $tenant = IndexColumn::nullAs('tenant_id', '00000000-0000-0000-0000-000000000000');
        $indexes->ensure('cms_installed_themes', 'uq_theme_slug_tenant', ['slug', $tenant], unique: true);

        // One active theme per tenant: an engine without partial indexes finds it with this one, and cannot tell
        // that there are two.
        $isPartial = $connection->dialect()->supportsPartialIndexes();
        $indexes->ensure(
            'cms_installed_themes',
            'uq_theme_active_tenant',
            $isPartial ? [$tenant] : ['tenant_id', 'is_active', 'deleted_at'],
            unique: $isPartial,
            where: 'is_active = true AND deleted_at IS NULL',
        );
    }

    public function down(ConnectionInterface $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS cms_installed_themes');
    }
};
