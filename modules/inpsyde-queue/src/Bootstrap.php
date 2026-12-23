<?php

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- WordPress has no API for a plugin's own tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- CREATE and DROP return nothing to cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- Changing the schema is what this class is for.

namespace Syde\Vendor\Zettle\Inpsyde\Queue;

use Syde\Vendor\Zettle\Inpsyde\Queue\Db\Table;

class Bootstrap
{
    /**
     * @var Table[]
     */
    private array $tables;

    public function __construct(Table ...$tables)
    {
        $this->tables = $tables;
    }

    public function activate(): void
    {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $prefix = $wpdb->get_blog_prefix();
        foreach ($this->tables as $table) {
            $tableName = $prefix . $table->name();
            $sql = "CREATE TABLE IF NOT EXISTS {$tableName} ({$table->schema()}) {$charset_collate};";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names and schemas come from code.
            $wpdb->query($sql);
        }
    }

    public function deactivate(): void
    {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix();

        foreach ($this->tables as $table) {
            $tableName = $prefix . $table->name();
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from code.
            $wpdb->query("DROP TABLE IF EXISTS {$tableName}");
        }
    }
}
