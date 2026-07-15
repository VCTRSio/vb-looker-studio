<?php

/**
 * Admin CRUD via ReportAdminController → the plugin's OWN JSON admin base
 * (Vctrs\Plugins\VbLookerStudio\Http\Controllers\Admin\AdminController), which returns
 * the ApiResponse envelope instead of core PluginAdminController's back() redirect
 * (extraction playbook Gotcha #17). The admin routes moved from
 * /dashboard/looker-studio/reports/{id}/admin to /api/v1/looker-studio/reports/{id}/admin
 * and now assertOk() + enveloped data. The AdminManageable trait behaviour (edit/soft-
 * delete/restore + audit) is unchanged from the core base.
 */

use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

require_once __DIR__.'/ls_bootstrap.php';

beforeEach(function () {
    lsInstallSignedAndBoot(lsBindTenant(pluginTestUser('rooftop_owner')->id));
});

function makeLookerReport(array $overrides = []): LookerStudioReport
{
    return LookerStudioReport::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Admin Report',
        'embed_url' => 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1',
        'display_order' => 0,
        'created_by' => (string) \Illuminate\Support\Str::uuid(),
    ], $overrides));
}

it('rooftop_owner can update a report via the admin route and it is audited', function () {
    $report = makeLookerReport(['name' => 'Original']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/looker-studio/reports/{$report->id}/admin", ['name' => 'Edited', 'category' => 'Ops'])
        ->assertOk()->assertJsonPath('status', 'success');

    $report->refresh();
    expect($report->name)->toBe('Edited')
        ->and($report->category)->toBe('Ops')
        ->and($report->edit_count)->toBe(1);

    expect(DB::table('audit_events')
        ->where('resource_type', 'looker_studio_reports')
        ->where('resource_id', $report->id)->count())->toBeGreaterThan(0);
});

it('admin update rejects a name longer than 200 chars with a 422', function () {
    $report = makeLookerReport(['name' => 'Keep']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/looker-studio/reports/{$report->id}/admin", ['name' => str_repeat('x', 201)])
        ->assertStatus(422);

    expect($report->refresh()->name)->toBe('Keep');
});

it('rooftop_owner can soft-delete and restore a report', function () {
    $report = makeLookerReport(['name' => 'Delete Me']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/looker-studio/reports/{$report->id}/admin", ['reason' => 'dupe'])
        ->assertOk();

    $report->refresh();
    expect($report->deleted_at)->not->toBeNull()
        ->and($report->delete_reason)->toBe('dupe');

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/looker-studio/reports/{$report->id}/admin/restore")
        ->assertOk();

    expect($report->refresh()->deleted_at)->toBeNull();
});

it('a user without looker-studio.admin.manage.rooftop is forbidden from admin actions', function () {
    $report = makeLookerReport(['name' => 'Locked']);

    $this->actingAs(pluginTestUser('rooftop_owner', ['-looker-studio.admin.manage.rooftop']))
        ->putJson("/api/v1/looker-studio/reports/{$report->id}/admin", ['name' => 'Hacked'])
        ->assertForbidden();

    expect($report->refresh()->name)->toBe('Locked');
});
