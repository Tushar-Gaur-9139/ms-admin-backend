<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep original contact details intact, including historical +91 formatting.
        $digits = "replace(replace(replace(replace(replace(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
        $mobile = "case when length($digits) = 12 and substr($digits, 1, 2) = '91' then substr($digits, 3) else $digits end";
        $keys = [
            'active_phone' => "case when deleted_at is null then $mobile end",
            'active_email' => "case when deleted_at is null then nullif(lower(trim(email)), '') end",
        ];

        foreach ($keys as $key => $sql) {
            if (DB::table('customers')->selectRaw('1')->whereRaw("($sql) is not null")->groupByRaw($sql)->havingRaw('count(*) > 1')->exists()) {
                throw new RuntimeException("Resolve duplicate $key values in customers before migrating.");
            }
        }

        Schema::table('customers', function (Blueprint $table) use ($keys) {
            foreach ($keys as $key => $sql) {
                $table->string($key)->nullable()->virtualAs($sql)->unique();
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['active_phone']);
            $table->dropUnique(['active_email']);
            $table->dropColumn(['active_phone', 'active_email']);
        });
    }
};
