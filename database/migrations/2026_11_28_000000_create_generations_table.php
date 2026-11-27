<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_submission_id');
            $table->text('api_key_label');
            $table->text('pixelforge_id')->nullable();
            $table->text('prompt');
            $table->text('size');
            $table->text('quality');
            $table->jsonb('reference_images');

            $table->text('status');
            $table->text('failure_code')->nullable();
            $table->text('failure_source')->nullable();
            $table->text('provider_error_code')->nullable();
            $table->text('provider_error_message')->nullable();

            $table->boolean('uncertain_attempt')->default(false);
            $table->text('uncertain_cause')->nullable();
            $table->integer('attempts')->default(0);
            $table->timestampTz('cycle_started_at', 6)->nullable();
            $table->integer('resend_count')->default(0);
            $table->timestampTz('last_activity_at', 6)->nullable();
            $table->timestampTz('next_check_at', 6)->nullable();
            $table->timestampTz('unconfirmed_since', 6)->nullable();
            $table->timestampTz('parked_at', 6)->nullable();

            $table->jsonb('rates')->nullable();
            $table->jsonb('usage')->nullable();
            $table->decimal('markup');
            $table->decimal('estimate_min_usd');
            $table->decimal('estimate_max_usd');
            $table->decimal('provider_cost_usd')->nullable();
            $table->decimal('charge_usd')->nullable();
            $table->text('charge_policy')->default('standard');

            $table->text('image_url')->nullable();
            $table->timestampTz('image_url_expires_at', 6)->nullable();
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('submitted_at', 6)->nullable();
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['user_id', 'client_submission_id']);
            $table->index(['api_key_label', 'status']);
            $table->index('pixelforge_id');
            $table->index('next_check_at');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE generations
    ALTER COLUMN markup TYPE numeric,
    ALTER COLUMN estimate_min_usd TYPE numeric,
    ALTER COLUMN estimate_max_usd TYPE numeric,
    ALTER COLUMN provider_cost_usd TYPE numeric,
    ALTER COLUMN charge_usd TYPE numeric,
    ADD CONSTRAINT generations_status_check CHECK (status IN ('pending', 'submitting', 'unconfirmed', 'queued', 'processing', 'succeeded', 'failed')),
    ADD CONSTRAINT generations_failure_code_check CHECK (failure_code IN ('generation_failed', 'provider_internal', 'provider_busy', 'content_policy', 'daily_limit', 'app_error')),
    ADD CONSTRAINT generations_failure_source_check CHECK (failure_source IN ('provider', 'local')),
    ADD CONSTRAINT generations_charge_policy_check CHECK (charge_policy IN ('standard', 'absorbed_anomaly'));

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON generations TO pf_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
