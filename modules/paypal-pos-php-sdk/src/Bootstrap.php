<?php

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Creates and drops the plugin's own tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Creates and drops the plugin's own tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- Creates and drops the plugin's own tables.

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DB\Table;
use wpdb;

class Bootstrap
{
    /** @var array<Table> */
    private array $tables;

    /**
     * Bootstrap constructor.
     *
     * @param Table ...$tables
     */
    public function __construct(Table ...$tables)
    {
        $this->tables = $tables;
    }

    public function activate(): void
    {
        global $wpdb;

        $this->createTables($wpdb);
    }

    /**
     * @param wpdb $wpdb
     */
    private function createTables(wpdb $wpdb): void
    {
        $charsetCollate = $wpdb->get_charset_collate();
        $prefix = $wpdb->get_blog_prefix();

        foreach ($this->tables as $table) {
            //phpcs:disable Syde.Files.LineLength.TooLong
            $sql = "CREATE TABLE IF NOT EXISTS {$prefix}{$table->name()} ({$table->schema()}) $charsetCollate;";
            // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query($sql);
        }
    }

    /**
     * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
     */
    public function deactivate(): void
    {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix();

        foreach ($this->tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table->name()}");
        }
    }
}
