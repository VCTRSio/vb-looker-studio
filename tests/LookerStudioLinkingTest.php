<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;

require_once __DIR__.'/ls_bootstrap.php';

const LS_EMBED = 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1';

function lsFakeInventory(): void
{
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $tenantType, string $tenantId, ?string $query = null, ?string $status = 'active', int $limit = 20): array
        {
            return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']];
        }

        public function lookupByVin(string $tenantType, string $tenantId, string $vin): ?array
        {
            return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX'];
        }
    });
}

function lsFakeStaff(): void
{
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $tenantType, string $tenantId, ?string $departmentId = null, ?string $search = null, int $limit = 100): array
        {
            return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']];
        }

        public function lookup(string $tenantType, string $tenantId, string $id, bool $includePii = false): ?array
        {
            return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops'];
        }
    });
}

function lsMakeReport($user): string
{
    // `test()` is Pest's accessor for the current TestCase — a free function has no
    // bound $this, so actingAs() must go through it.
    return (string) test()->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LS_EMBED,
    ])->json('data.id');
}

function lsEdges(string $reportId): array
{
    $ctx = app(TenantContext::class);

    return app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), LookerRelation::SOURCE_TYPE, $reportId);
}

it('fires a feed event when a report is connected', function () {
    $user = lsFeatureUser();
    Event::fake([FeedEventRequested::class]);

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', ['name' => 'Sales', 'embedUrl' => LS_EMBED]);
    $res->assertCreated(); // store() returns 201
    $reportId = (string) $res->json('data.id');

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->sourceId === $reportId && $e->eventType === 'looker-studio.report.connected');
});

it('fires a feed event when a report is updated', function () {
    $user = lsFeatureUser();
    $reportId = lsMakeReport($user);
    Event::fake([FeedEventRequested::class]);

    $this->actingAs($user)->putJson("/api/v1/looker-studio/reports/{$reportId}", ['name' => 'Sales v2', 'embedUrl' => LS_EMBED])->assertOk();

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->sourceId === $reportId && $e->eventType === 'looker-studio.report.updated');
});

it('lists inventory + staff link targets (empty when the seam is unavailable)', function () {
    $user = lsFeatureUser();

    $this->actingAs($user)->getJson('/api/v1/looker-studio/link-targets/inventory')->assertOk()->assertJsonPath('data.vehicles', []);
    $this->actingAs($user)->getJson('/api/v1/looker-studio/link-targets/staff')->assertOk()->assertJsonPath('data.employees', []);

    lsFakeInventory();
    lsFakeStaff();
    expect($this->actingAs($user)->getJson('/api/v1/looker-studio/link-targets/inventory')->json('data.vehicles.0.vin'))->toBe('1HGCM82633A004352');
    expect($this->actingAs($user)->getJson('/api/v1/looker-studio/link-targets/staff')->json('data.employees.0.display_name'))->toBe('Sam Steward');
});

it('assigns + removes an inventory (VIN) tag as an about edge', function () {
    $user = lsFeatureUser();
    lsFakeInventory();
    $reportId = lsMakeReport($user);

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1hgcm82633a004352',
    ])->assertOk();

    $edges = lsEdges($reportId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('inventory.vehicle')
        ->and($edges[0]['target_id'])->toBe('1HGCM82633A004352') // uppercased
        ->and($edges[0]['relation'])->toBe(LookerRelation::ABOUT);

    $this->actingAs($user)->deleteJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352',
    ])->assertOk();
    expect(lsEdges($reportId))->toBe([]);
});

it('assigns a staff steward as a stewarded_by edge', function () {
    $user = lsFeatureUser();
    lsFakeStaff();
    $reportId = lsMakeReport($user);
    $empId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'staff.employee', 'targetId' => $empId,
    ])->assertOk();

    $edges = lsEdges($reportId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('staff.employee')
        ->and($edges[0]['target_id'])->toBe($empId)
        ->and($edges[0]['relation'])->toBe(LookerRelation::STEWARDED_BY);
});

it('rejects attaching an inventory VIN that does not resolve in the directory (422)', function () {
    $user = lsFeatureUser();
    // Seam available but the VIN resolves to nothing → the edge would be unresolvable.
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $tenantType, string $tenantId, ?string $query = null, ?string $status = 'active', int $limit = 20): array
        {
            return [];
        }

        public function lookupByVin(string $tenantType, string $tenantId, string $vin): ?array
        {
            return null;
        }
    });
    $reportId = lsMakeReport($user);

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352',
    ])->assertStatus(422);
    expect(lsEdges($reportId))->toBe([]);
});

it('rejects attaching a staff id that does not resolve in the directory (422)', function () {
    $user = lsFeatureUser();
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $tenantType, string $tenantId, ?string $departmentId = null, ?string $search = null, int $limit = 100): array
        {
            return [];
        }

        public function lookup(string $tenantType, string $tenantId, string $id, bool $includePii = false): ?array
        {
            return null;
        }
    });
    $reportId = lsMakeReport($user);

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'staff.employee', 'targetId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
    ])->assertStatus(422);
    expect(lsEdges($reportId))->toBe([]);
});

it('rejects attaching when the sibling directory seam is unavailable (422)', function () {
    $user = lsFeatureUser();
    // No inventory/staff seam bound → attach must 422 rather than persist an
    // edge no directory can resolve.
    $reportId = lsMakeReport($user);

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352',
    ])->assertStatus(422);
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'staff.employee', 'targetId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
    ])->assertStatus(422);
    expect(lsEdges($reportId))->toBe([]);
});

it('rejects an unknown targetType', function () {
    $user = lsFeatureUser();
    $reportId = lsMakeReport($user);

    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", [
        'targetType' => 'customer.person', 'targetId' => 'x',
    ])->assertStatus(422);
});

it('unlinks all edges when a report is soft-deleted', function () {
    $user = lsFeatureUser();
    lsFakeInventory();
    $reportId = lsMakeReport($user);
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    expect(lsEdges($reportId))->toHaveCount(1);

    $this->actingAs($user)->deleteJson("/api/v1/looker-studio/reports/{$reportId}")->assertOk();
    expect(lsEdges($reportId))->toBe([]);
});

it('unlinks all edges when a report is soft-deleted via the admin path', function () {
    $user = lsFeatureUser();
    lsFakeInventory();
    $reportId = lsMakeReport($user);
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    expect(lsEdges($reportId))->toHaveCount(1)
        ->and(lsEdges($reportId)[0]['relation'])->toBe(LookerRelation::ABOUT);

    // Admin route requires looker-studio.admin.manage.rooftop (rooftop_owner carries it).
    $this->actingAs($user)->deleteJson("/api/v1/looker-studio/reports/{$reportId}/admin")->assertOk();

    // Report is gone from the active list AND the edge is fully removed.
    $ids = collect($this->actingAs($user)->getJson('/api/v1/looker-studio/reports')->json('data.reports'))->pluck('id')->all();
    expect($ids)->not->toContain($reportId);
    expect(lsEdges($reportId))->toBe([]);
});
