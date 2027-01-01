<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Makes keys that differ only in case, accents or trailing spaces distinct. utf8mb4_bin would
     * still ignore trailing spaces, so this needs a NO PAD collation. SQLite and PostgreSQL already compare exactly.
     */
    public function up(): void
    {
        $collation = match (true) {
            $this->isMariaDb() => 'utf8mb4_nopad_bin',
            $this->isMySql() => 'utf8mb4_0900_bin',
            default => null,
        };

        if ($collation !== null) {
            $this->changeCollation($collation);
        }
    }

    /**
     * Fails without changing anything while a project holds keys that the old collation treats as equal.
     */
    public function down(): void
    {
        if ($this->isMySql() || $this->isMariaDb()) {
            $this->changeCollation(DB::connection()->getConfig('collation'));
        }
    }

    private function changeCollation(string $collation): void
    {
        Schema::table('translation_keys', function (Blueprint $table) use ($collation): void {
            $table->string('key')->collation($collation)->change();
        });
    }

    private function isMySql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /** MariaDB is also reachable through Laravel's mysql driver. */
    private function isMariaDb(): bool
    {
        $connection = DB::connection();

        return $connection instanceof MySqlConnection && $connection->isMaria();
    }
};
