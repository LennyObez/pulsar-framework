<?php

declare(strict_types=1);

use Pulsar\Database\ConnectionInterface;
use Pulsar\Database\Migration\MigrationInterface;
use Pulsar\Database\Schema\IndexColumn;
use Pulsar\Database\Schema\IndexOperations;
use Pulsar\Database\Schema\SchemaCapabilities;
use Pulsar\Extension\Forum\Migration\ForumDdl;

return new class implements MigrationInterface {
    public function up(ConnectionInterface $connection): void
    {
        $driver = $connection->driver();
        $indexes = new IndexOperations($connection);

        $noSelfParent = new SchemaCapabilities($driver)->supportsCheckOnForeignKey()
            ? 'CONSTRAINT chk_category_no_self_parent CHECK (parent_id IS NULL OR parent_id != id)'
            : 'is_own_parent BOOLEAN GENERATED ALWAYS AS (parent_id = id) VIRTUAL,
                CONSTRAINT chk_category_no_self_parent CHECK (is_own_parent IS NULL OR is_own_parent = 0)';

        $connection->execute(ForumDdl::adapt(<<<SQL
            CREATE TABLE IF NOT EXISTS forum_categories (
                id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(36) DEFAULT NULL,
                parent_id VARCHAR(36) DEFAULT NULL,
                name VARCHAR(200) NOT NULL DEFAULT '',
                slug VARCHAR(200) NOT NULL,
                description TEXT DEFAULT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_locked BOOLEAN NOT NULL DEFAULT FALSE,
                thread_count INTEGER NOT NULL DEFAULT 0,
                post_count INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                deleted_at TIMESTAMPTZ DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_category_parent FOREIGN KEY (parent_id) REFERENCES forum_categories (id) ON DELETE SET NULL,
                $noSelfParent
            )
            SQL, $driver));

        $indexes->ensure(
            'forum_categories',
            'uq_category_slug_tenant',
            ['slug', IndexColumn::nullAs('tenant_id', '00000000-0000-0000-0000-000000000000')],
            unique: true,
        );

        $indexes->ensure('forum_categories', 'idx_category_parent_sort', ['parent_id', 'sort_order']);
    }

    public function down(ConnectionInterface $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS forum_categories');
    }
};
