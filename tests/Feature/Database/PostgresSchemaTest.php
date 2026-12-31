<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class PostgresSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Schema inspection requires the configured PostgreSQL connection in the testing environment.');
        }
    }

    public function test_custom_migrations_are_applied_to_the_configured_postgresql_database(): void
    {
        $files = File::glob(database_path('migrations/2026_12_11_1800*.php'));

        $this->assertIsArray($files);
        $this->assertCount(10, $files);

        $migrations = collect($files)->map(fn (string $file): string => File::name($file))->all();

        $this->assertEqualsCanonicalizing(
            $migrations,
            DB::table('migrations')->whereIn('migration', $migrations)->pluck('migration')->all(),
        );

        foreach ([
            'users', 'clients', 'quotes', 'quote_versions', 'quote_items',
            'quote_materials', 'receipts', 'expenses', 'quote_cancellations', 'fiscal_invoices',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table: {$table}");
        }
    }

    public function test_snapshots_are_stored_as_native_postgresql_jsonb(): void
    {
        $versionColumns = collect(Schema::getColumns('quote_versions'))->keyBy('name');
        $invoiceColumns = collect(Schema::getColumns('fiscal_invoices'))->keyBy('name');

        $this->assertSame('jsonb', $versionColumns['client_snapshot']['type_name']);
        $this->assertSame('jsonb', $invoiceColumns['request_snapshot']['type_name']);
    }

    public function test_approved_version_foreign_key_exists_in_postgresql(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('quotes'))->keyBy('name');
        $foreignKey = $foreignKeys['quotes_approved_version_id_id_foreign'];

        $this->assertSame(['approved_version_id', 'id'], $foreignKey['columns']);
        $this->assertSame('quote_versions', $foreignKey['foreign_table']);
        $this->assertSame(['id', 'quote_id'], $foreignKey['foreign_columns']);
        $this->assertSame('restrict', $foreignKey['on_delete']);
    }
}
