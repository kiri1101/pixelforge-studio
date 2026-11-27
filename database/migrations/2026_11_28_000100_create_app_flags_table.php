<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_flags', function (Blueprint $table) {
            $table->id();
            $table->text('key');
            $table->timestampTz('set_at', 6);
            $table->timestampTz('expires_at', 6)->nullable();
            $table->timestampTz('cleared_at', 6)->nullable();
            $table->text('cleared_by')->nullable();
            $table->index('key');
        });

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_app') THEN
        GRANT SELECT, INSERT, UPDATE ON app_flags TO pf_app;
        GRANT USAGE, SELECT ON SEQUENCE app_flags_id_seq TO pf_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('app_flags');
    }
};
