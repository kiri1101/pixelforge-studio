<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->timestampTz('fetched_at');
            $table->jsonb('body');
        });

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON pricing_snapshots TO pf_app;
        GRANT USAGE, SELECT ON SEQUENCE pricing_snapshots_id_seq TO pf_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_snapshots');
    }
};
