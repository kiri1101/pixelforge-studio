<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->timestampTz('occurred_at', 6);
            $table->text('type');
            $table->text('request_id')->nullable();
            $table->uuid('generation_id')->nullable();
            $table->jsonb('payload');
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
        });

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_app') THEN
        GRANT SELECT, INSERT ON audit_events TO pf_app;
        GRANT USAGE, SELECT ON SEQUENCE audit_events_id_seq TO pf_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
