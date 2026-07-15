<?php

/**
 * API-surface proof for the extracted plugin. The original core LookerStudioReport
 * behaviour was served through server-rendered Inertia pages (LookerStudio/Index +
 * LookerStudio/Manage) with back()/redirect() mutations. Extracted, the plugin is an
 * uploaded module-UI plugin: its React left the core Vite build and the behaviour is
 * proven against the session-authed /api/v1/looker-studio JSON surface (enveloped).
 */

use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

require_once __DIR__.'/ls_bootstrap.php';

const LS_VALID_EMBED = 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1';

beforeEach(function () {
    lsInstallSignedAndBoot(lsBindTenant(pluginTestUser('rooftop_owner')->id));
});

function lsSeedReport(string $userId, array $overrides = []): LookerStudioReport
{
    return LookerStudioReport::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Monthly Sales',
        'embed_url' => LS_VALID_EMBED,
        'display_order' => 0,
        'created_by' => $userId,
    ], $overrides));
}

it('lists the active reports for a permitted user (enveloped, tenant-scoped)', function () {
    $u = pluginTestUser('rooftop_owner');
    lsSeedReport($u->id, ['name' => 'Alpha', 'display_order' => 1]);
    lsSeedReport($u->id, ['name' => 'Beta', 'display_order' => 0]);

    $res = $this->actingAs($u)->getJson('/api/v1/looker-studio/reports')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $reports = $res->json('data.reports');
    expect($reports)->toHaveCount(2)
        ->and($reports[0]['name'])->toBe('Beta')   // ordered by display_order then name
        ->and($reports[0])->toHaveKeys(['id', 'name', 'description', 'category', 'embed_url', 'display_order']);
});

it('excludes soft-deleted reports from the list', function () {
    $u = pluginTestUser('rooftop_owner');
    lsSeedReport($u->id, ['name' => 'Live']);
    lsSeedReport($u->id, ['name' => 'Gone', 'deleted_at' => now()]);

    $res = $this->actingAs($u)->getJson('/api/v1/looker-studio/reports')->assertOk();
    expect($res->json('data.reports'))->toHaveCount(1)
        ->and($res->json('data.reports.0.name'))->toBe('Live');
});

it('creates a report via the write path (audited)', function () {
    $u = pluginTestUser('rooftop_owner');

    $this->actingAs($u)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Fixed Ops KPIs',
        'embedUrl' => LS_VALID_EMBED,
        'category' => 'Fixed Ops',
        'displayOrder' => 3,
    ])->assertStatus(201)->assertJsonPath('status', 'success')
        ->assertJsonPath('data.name', 'Fixed Ops KPIs');

    $report = LookerStudioReport::withoutTenantScope()->where('name', 'Fixed Ops KPIs')->firstOrFail();
    expect($report->embed_url)->toBe(LS_VALID_EMBED)
        ->and($report->display_order)->toBe(3)
        ->and((string) $report->created_by)->toBe((string) $u->id)
        ->and((string) $report->tenant_id)->toBe(PLUGIN_TEST_TENANT);

    expect(DB::table('audit_events')
        ->where('resource_type', 'looker_studio_reports')
        ->where('resource_id', $report->id)->count())->toBeGreaterThan(0);
});

it('rejects a non-Looker-Studio embed URL with a 422', function () {
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/looker-studio/reports', [
            'name' => 'Evil',
            'embedUrl' => 'https://example.com/embed/reporting/x/page/y',
        ])
        ->assertStatus(422)
        ->assertJsonPath('status', 'error');

    expect(LookerStudioReport::withoutTenantScope()->where('name', 'Evil')->exists())->toBeFalse();
});

it('updates a report and bumps its edit_count', function () {
    $u = pluginTestUser('rooftop_owner');
    $report = lsSeedReport($u->id, ['name' => 'Before']);

    $this->actingAs($u)->putJson("/api/v1/looker-studio/reports/{$report->id}", [
        'name' => 'After',
        'embedUrl' => LS_VALID_EMBED,
        'category' => 'Sales',
    ])->assertOk()->assertJsonPath('data.name', 'After');

    $report->refresh();
    expect($report->name)->toBe('After')
        ->and($report->category)->toBe('Sales')
        ->and($report->edit_count)->toBe(1)
        ->and($report->edited_by_id)->toBe((string) $u->id);
});

it('soft-deletes a report with a reason', function () {
    $u = pluginTestUser('rooftop_owner');
    $report = lsSeedReport($u->id);

    $this->actingAs($u)->deleteJson("/api/v1/looker-studio/reports/{$report->id}", ['reason' => 'stale'])
        ->assertOk();

    $report->refresh();
    expect($report->deleted_at)->not->toBeNull()
        ->and($report->delete_reason)->toBe('stale')
        ->and($report->deleted_by_id)->toBe((string) $u->id);
});

it('reorders reports by display_order', function () {
    $u = pluginTestUser('rooftop_owner');
    $a = lsSeedReport($u->id, ['name' => 'A', 'display_order' => 0]);
    $b = lsSeedReport($u->id, ['name' => 'B', 'display_order' => 1]);

    $this->actingAs($u)->postJson('/api/v1/looker-studio/reports/reorder', [
        'order' => [
            ['reportId' => $a->id, 'displayOrder' => 5],
            ['reportId' => $b->id, 'displayOrder' => 2],
        ],
    ])->assertOk()->assertJsonPath('data.reordered', 2);

    expect($a->refresh()->display_order)->toBe(5)
        ->and($b->refresh()->display_order)->toBe(2);
});

it('forbids a user without manage permission from creating a report', function () {
    $viewer = pluginTestUser('rooftop_owner', ['-looker-studio.manage.rooftop']);

    $this->actingAs($viewer)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Nope',
        'embedUrl' => LS_VALID_EMBED,
    ])->assertForbidden();
});

it('forbids a user without view permission from listing reports', function () {
    $noView = pluginTestUser('rooftop_owner', ['-looker-studio.view.rooftop']);

    $this->actingAs($noView)->getJson('/api/v1/looker-studio/reports')->assertForbidden();
});
