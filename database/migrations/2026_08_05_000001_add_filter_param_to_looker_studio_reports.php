<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: a nullable Looker Studio URL-parameter NAME per report. When set, a linked
 * report opens pre-filtered by the linked entity's id (VIN / employee id) via Looker's
 * ?params={"<name>":"<value>"} mechanism (built at read time). No RLS change — the
 * table already carries fail-closed tenant RLS from the create migration.
 */
return new class extends Migration
{
    private const T = 'looker_studio_reports';

    public function up(): void
    {
        if (Schema::hasTable(self::T) && ! Schema::hasColumn(self::T, 'filter_param')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->text('filter_param')->nullable()->after('embed_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::T) && Schema::hasColumn(self::T, 'filter_param')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->dropColumn('filter_param');
            });
        }
    }
};
