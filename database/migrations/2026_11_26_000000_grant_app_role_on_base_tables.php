<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON
            users, password_reset_tokens, sessions, cache, cache_locks,
            jobs, job_batches, failed_jobs, passkeys
            TO pf_app;
        GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO pf_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void {}
};
