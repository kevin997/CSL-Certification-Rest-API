<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['activities', 'blocks', 'video_contents'];

    public function up(): void
    {
        $connection = DB::connection();
        $mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $previousTimeout = null;
        if ($mysql) {
            $previousTimeout = (int) $connection->selectOne('SELECT @@SESSION.lock_wait_timeout AS timeout_value', [], false)->timeout_value;
        }

        try {
            if ($mysql) {
                $connection->statement('SET SESSION lock_wait_timeout = 5');
            }
            foreach (self::TABLES as $table) {
                $titleMissing = ! Schema::hasColumn($table, 'title_html');
                $descriptionMissing = ! Schema::hasColumn($table, 'description_html');
                if (! $titleMissing && ! $descriptionMissing) {
                    continue;
                }
                if ($mysql) {
                    $columns = array_filter([
                        $titleMissing ? 'ADD COLUMN title_html TEXT NULL' : null,
                        $descriptionMissing ? 'ADD COLUMN description_html MEDIUMTEXT NULL' : null,
                    ]);
                    // Fail fast on engines or tables that cannot perform an instant change.
                    $connection->statement('ALTER TABLE '.$connection->getSchemaGrammar()->wrapTable($table)
                        .' '.implode(', ', $columns).', ALGORITHM=INSTANT');

                    continue;
                }
                Schema::table($table, function (Blueprint $table) use ($titleMissing, $descriptionMissing) {
                    if ($titleMissing) {
                        $table->text('title_html')->nullable();
                    }
                    if ($descriptionMissing) {
                        $table->mediumText('description_html')->nullable();
                    }
                });
            }
        } finally {
            if ($previousTimeout !== null) {
                $connection->statement('SET SESSION lock_wait_timeout = '.$previousTimeout);
            }
        }
    }

    public function down(): void
    {
        // Production rollback redeploys the previous app; retain these columns and their data.
        // This destructive down path is for disposable test/development databases only.
        if (app()->isProduction()) {
            throw new RuntimeException('Keep rich metadata columns when rolling back the production application.');
        }

        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['title_html', 'description_html']));
        }
    }
};
