<?php

use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/ls_bootstrap.php';

it('creates the looker_studio_reports table with expected columns', function () {
    lsRunMigrations();
    expect(Schema::hasTable('looker_studio_reports'))->toBeTrue();
    expect(Schema::hasColumns('looker_studio_reports', [
        'id', 'tenant_type', 'tenant_id', 'name', 'description', 'category', 'embed_url',
        'display_order', 'created_by', 'created_at', 'updated_at', 'deleted_at',
        'deleted_by_id', 'delete_reason', 'edited_at', 'edited_by_id', 'edit_count',
    ]))->toBeTrue();
});

it('applies the fail-closed tenant_isolation policy + FORCE on looker_studio_reports', function () {
    lsRunMigrations();
    $t = 'looker_studio_reports';
    $pol = \DB::selectOne('SELECT polname FROM pg_policy WHERE polrelid = ?::regclass', ["public.{$t}"]);
    expect($pol?->polname)->toBe("{$t}_tenant_isolation");
    $forced = \DB::selectOne('SELECT relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ["public.{$t}"]);
    expect($forced?->relforcerowsecurity)->toBeTrue();
});
