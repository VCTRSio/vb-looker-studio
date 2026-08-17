<?php

declare(strict_types=1);

use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;

require_once __DIR__.'/ls_bootstrap.php';

const LSR_EMBED = 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1';

function lsrFakeInventory(): void
{
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $t, string $i, ?string $q = null, ?string $s = 'active', int $l = 20): array { return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']]; }
        public function lookupByVin(string $t, string $i, string $vin): ?array { return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']; }
    });
}

function lsrFakeStaff(): void
{
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $t, string $i, ?string $d = null, ?string $s = null, int $l = 100): array { return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']]; }
        public function lookup(string $t, string $i, string $id, bool $pii = false): ?array { return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops']; }
    });
}

it('resolves link labels + a deep link when filter_param is set', function () {
    $user = lsFeatureUser();
    lsrFakeInventory();
    lsrFakeStaff();

    $reportId = (string) $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSR_EMBED, 'filterParam' => 'ds_vin',
    ])->json('data.id');
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$reportId}/links", ['targetType' => 'staff.employee', 'targetId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->assertOk();

    $rows = $this->actingAs($user)->getJson('/api/v1/looker-studio/reports')->assertOk()->json('data.reports');
    $report = collect($rows)->firstWhere('id', $reportId);
    $links = collect($report['links']);

    expect($links)->toHaveCount(2);
    $inv = $links->firstWhere('targetType', 'inventory.vehicle');
    expect($inv['label'])->toBe('2021 Honda Accord EX');
    // Deep link carries Looker's ?params={"ds_vin":"<VIN>"} (URL-encoded).
    expect($inv['deepLinkUrl'])->toContain('params=');
    expect(urldecode($inv['deepLinkUrl']))->toContain('{"ds_vin":"1HGCM82633A004352"}');
    $staff = $links->firstWhere('targetType', 'staff.employee');
    expect($staff['label'])->toBe('Sam Steward');
    // filter_param is a VEHICLE-dimension filter: a staff edge is an ownership tag, not a
    // pre-filter link, so it must NOT carry a deepLinkUrl even when filter_param is set.
    expect($staff['deepLinkUrl'])->toBeNull();
});

it('returns a null deepLinkUrl when the report has no filter_param, and empty links with no edges', function () {
    $user = lsFeatureUser();
    lsrFakeInventory();

    // report WITHOUT filter_param, one inventory edge
    $linkedId = (string) $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', ['name' => 'A', 'embedUrl' => LSR_EMBED])->json('data.id');
    $this->actingAs($user)->postJson("/api/v1/looker-studio/reports/{$linkedId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    // report with NO edges
    $bareId = (string) $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', ['name' => 'B', 'embedUrl' => LSR_EMBED])->json('data.id');

    $rows = $this->actingAs($user)->getJson('/api/v1/looker-studio/reports')->assertOk()->json('data.reports');
    $linked = collect($rows)->firstWhere('id', $linkedId);
    expect($linked['links'])->toHaveCount(1)
        ->and($linked['links'][0]['deepLinkUrl'])->toBeNull();
    $bare = collect($rows)->firstWhere('id', $bareId);
    expect($bare['links'])->toBe([]);
});
