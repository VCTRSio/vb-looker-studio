<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * looker_studio_reports — matches docker/postgres/init/01-schema.sql column-for-column.
 *
 * Sanctioned divergence: tenant_type native pg enum → string (the RLS predicate casts
 * (tenant_type)::text, so it is enum/string agnostic). created_at/updated_at are
 * nullable-no-default here vs the source NOT NULL DEFAULT now() — Eloquent supplies the
 * values, functionally fine (playbook Gotcha #7).
 *
 * The in-tree table carries `ENABLE ROW LEVEL SECURITY` in 01-schema.sql but NO baseline
 * policy at all — its real fail-closed tenant isolation comes from the core
 * database/migrations/2026_07_12_000002_enforce_real_rls.php sweep, which never travels
 * with the extracted plugin. A clean external install is therefore never swept, so this
 * migration reproduces the verbatim fail-closed RLS (ENABLE + <t>_tenant_isolation policy
 * + FORCE + guarded app_user grant). Skipping it would ship a cross-tenant leak.
 */
return new class extends Migration
{
    private const T = 'looker_studio_reports';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->text('name');
                $t->text('description')->nullable();
                $t->text('category')->nullable();
                $t->text('embed_url');
                $t->integer('display_order')->default(0);
                $t->uuid('created_by');
                $t->timestampsTz(); // created_at/updated_at default now() supplied by Eloquent
                $t->timestampTz('deleted_at')->nullable();
                $t->uuid('deleted_by_id')->nullable();
                $t->text('delete_reason')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->uuid('edited_by_id')->nullable();
                $t->integer('edit_count')->default(0);
            });

            // Partial index (WHERE) + composite ordering index — raw so the partial
            // predicate is expressible (Blueprint cannot express WHERE clauses).
            DB::statement('CREATE INDEX idx_looker_studio_reports_active ON public.looker_studio_reports USING btree (tenant_type, tenant_id) WHERE deleted_at IS NULL');
            DB::statement('CREATE INDEX looker_studio_reports_tenant_idx ON public.looker_studio_reports USING btree (tenant_type, tenant_id, display_order)');
        }

        $this->applyRls();
    }

    /**
     * Reproduce the platform's fail-closed tenant RLS. The predicate is copied
     * byte-for-byte from core's enforce_real_rls. Applied UNCONDITIONALLY (not behind
     * the hasTable guard) so it lands on every substrate — a host that already owns the
     * table (adopted from the in-tree plugin) still gets FORCE RLS reasserted.
     */
    private function applyRls(): void
    {
        $t = self::T;
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
