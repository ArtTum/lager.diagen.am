<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'code' => 'purchases.delete',
            'title' => 'Գնումների պատվերներ — Ջնջել',
            'module' => 'purchases',
        ]);
    }

    public function down(): void
    {
        // The permission and its grants may predate this migration.
    }
};
