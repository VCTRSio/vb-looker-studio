# vb-looker-studio Expand (Contextual Linking + Guided Capture) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give Looker Studio reports cross-plugin entity links, let a linked report open pre-filtered by the entity it's about, and make reports far easier to add — all additive and zero-core.

**Architecture:** The plugin owns `looker_studio_reports`. Links are `entity_references` edges written via the host `App\Support\EntityReferenceService`; display labels + deep-links resolve live at read time via the optional `InventoryDirectory`/`StaffDirectory` seams. Guided capture normalizes raw input before the existing strict embed-URL regex. No sibling Eloquent model is imported; every seam is `class import + app()`.

**Tech Stack:** PHP 8 / Laravel (Pest tests via `scripts/test-in-app.sh`), TypeScript ESM UI (`R.createElement`, vitest + vite).

## Global Constraints

- **ZERO core edits.** Never modify `/home/carmelo/Work/VCTRS/vctrbase-php`. After every task, `git -C ../../vctrbase-php status --porcelain` must be EMPTY. Consume host seams by import + `app()`: `App\Support\EntityReferenceService`, `App\Support\TenantContext`, `App\Support\ApiResponse`, `App\Events\FeedEventRequested`, and the OPTIONAL `Vctrs\Plugins\InventoryHub\InventoryDirectory` / `Vctrs\Plugins\StaffHub\StaffDirectory`.
- **Namespace** `Vctrs\Plugins\VbLookerStudio`. Manifest slug `vb-looker-studio`.
- **Relation vocabulary is plugin-local** (`LookerRelation` consts) — `EntityReferenceService::link()` does not validate the relation string against core `EntityRelation`.
- **Optional-seam discipline:** every sibling-directory consumption is guarded `class_exists(X) && app()->bound(X)` and degrades to empty/null — never a 500.
- **Additive posture:** the new `filter_param` column is purely additive; all existing `present()` fields and the reports read shape are unchanged except for the added `filter_param` + `links` keys.
- **Grant slug:** the route-authoritative permissions are `looker-studio.view.rooftop`, `looker-studio.manage.rooftop`, `looker-studio.admin.manage.rooftop` (per `src/routes.php` + `manifest.json`).
- **Test harness:** `bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/<File>.php`. `lsFeatureUser()` returns a rooftop_owner (carries all `looker-studio.*`) and installs+boots the signed plugin. The sibling inventory-hub/staff-hub plugins are NOT enabled standalone → bind FAKE directories via `app()->instance(...)`. Feed asserts via `Event::fake([FeedEventRequested::class])`. **No vault dependency exists in this plugin — no vault fake and no vault-gated skips.**

## Host seam signatures (verified at core `dda744c`)

- `EntityReferenceService::link($tt,$tid,$sourceType,$sourceId,$targetType,$targetId,$relation,$createdBy=null): string` (idempotent firstOrCreate); `unlink($tt,$tid,$sourceType,$sourceId,$targetType,$targetId,$relation): void`; `forSource($tt,$tid,$sourceType,$sourceId): list<array{target_type,target_id,relation}>`; `resolveManyForSources($tt,$tid,$sourceType,array $sourceIds): array<string,list<array{target_type,target_id,relation}>>` (map keyed by EVERY requested id, empty list for none).
- `InventoryDirectory::search($tt,$tid,?$query=null,?$status='active',$limit=20): array` returns PICKER_FIELDS rows `[vin,stock_number,year,make,model,trim,exterior_color,condition,status]` — **no `id`**; `lookupByVin($tt,$tid,$vin): ?array` (uppercases vin), same fields.
- `StaffDirectory::listAssignable($tt,$tid,?$departmentId=null,?$search=null,$limit=100): array` returns `[id,display_name,department_name]` (NO email); `lookup($tt,$tid,$id): ?array` same fields.
- `FeedEventRequested` — core event, 13-arg NAMED ctor: `tenantType,tenantId,actorType,actorId,sourceType,sourceId,pluginNamespace,eventType,summary,priority='normal',tags=[],detailPayload=[],traceId=''`. Feed listener absent standalone → a no-op.
- `TenantContext::userId()`, `activeTenantType()`, `activeTenantId()`.
- `LookerStudioReport extends PluginModel` which has `$guarded = []` → `filter_param` is mass-assignable with no fillable change.

---

### Task 1: `LookerRelation` vocab + `LinksReports` trait + `LinkTargetController` + feed events + destroy cleanup

**Files:**
- Create: `src/Support/LookerRelation.php`
- Create: `src/Http/Controllers/Concerns/LinksReports.php`
- Create: `src/Http/Controllers/LinkTargetController.php`
- Modify: `src/routes.php` (4 routes + import)
- Modify: `src/Http/Controllers/ReportController.php` (store/update fire feed; destroy unlinks edges)
- Test: `tests/LookerStudioLinkingTest.php`

**Interfaces:**
- Produces: `Vctrs\Plugins\VbLookerStudio\Support\LookerRelation` (consts below). `LinksReports` trait with `fireReportFeed(LookerStudioReport $report, string $eventType, string $summary, TenantContext $ctx): void` and `unlinkAllEdges(TenantContext $ctx, string $reportId): void`. `LinkTargetController` endpoints: `GET /link-targets/inventory` → `{vehicles:[{vin,label}]}`; `GET /link-targets/staff` → `{employees:[{id,display_name}]}`; `POST/DELETE /reports/{id}/links` `{targetType,targetId}`. (Task 3 adds `resolveLinkLabel` + `buildDeepLink` to the trait.)

- [ ] **Step 1: Write `LookerRelation`**

Create `src/Support/LookerRelation.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges.
 * ABOUT/STEWARDED_BY reuse core App\Support\EntityRelation's shared string values;
 * link() does not validate against the core enum, so we redeclare here to keep this
 * Expand pass self-contained and zero-core. (No vault relation — looker-studio has no
 * document concept.)
 */
final class LookerRelation
{
    public const SOURCE_TYPE = 'vb-looker-studio.report';

    /** report → an inventory vehicle it is about (target_id = VIN). */
    public const ABOUT = 'about';
    public const INVENTORY_TARGET_TYPE = 'inventory.vehicle';

    /** report → the staff employee who stewards it (target_id = employee id). */
    public const STEWARDED_BY = 'stewarded_by';
    public const STAFF_TARGET_TYPE = 'staff.employee';
}
```

- [ ] **Step 2: Write the `LinksReports` trait (feed + unlink)**

Create `src/Http/Controllers/Concerns/LinksReports.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Http\Controllers\Concerns;

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;

trait LinksReports
{
    /**
     * Remove every entity_references edge sourced from this report (inventory/staff
     * tags), so a soft-deleted report stops appearing in other plugins' forTarget reads.
     */
    protected function unlinkAllEdges(TenantContext $ctx, string $reportId): void
    {
        $refs = app(EntityReferenceService::class);
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        foreach ($refs->forSource($tt, $tid, LookerRelation::SOURCE_TYPE, $reportId) as $edge) {
            $refs->unlink($tt, $tid, LookerRelation::SOURCE_TYPE, $reportId, $edge['target_type'], $edge['target_id'], $edge['relation']);
        }
    }

    /**
     * Best-effort feed event (the feed plugin's WriteFeedEvent is the sole listener;
     * absent → a no-op). Never blocks the request.
     */
    protected function fireReportFeed(LookerStudioReport $report, string $eventType, string $summary, TenantContext $ctx): void
    {
        try {
            event(new FeedEventRequested(
                tenantType: (string) $report->tenant_type,
                tenantId: (string) $report->tenant_id,
                actorType: 'user',
                actorId: $ctx->userId(),
                sourceType: 'vb-looker-studio',
                sourceId: (string) $report->id,
                pluginNamespace: 'vb-looker-studio',
                eventType: $eventType,
                summary: $summary,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
```

- [ ] **Step 3: Write `LinkTargetController`**

Create `src/Http/Controllers/LinkTargetController.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;

class LinkTargetController extends Controller
{
    /** targetType → the relation the server assigns for it (client never picks the relation). */
    private const RELATION_FOR = [
        LookerRelation::INVENTORY_TARGET_TYPE => LookerRelation::ABOUT,
        LookerRelation::STAFF_TARGET_TYPE => LookerRelation::STEWARDED_BY,
    ];

    private function inventoryAvailable(): bool
    {
        return class_exists(InventoryDirectory::class) && app()->bound(InventoryDirectory::class);
    }

    private function staffAvailable(): bool
    {
        return class_exists(StaffDirectory::class) && app()->bound(StaffDirectory::class);
    }

    public function inventory(Request $request): JsonResponse
    {
        if (! $this->inventoryAvailable()) {
            return ApiResponse::success(['vehicles' => []]);
        }
        $ctx = app(TenantContext::class);
        $rows = app(InventoryDirectory::class)->search($ctx->activeTenantType(), $ctx->activeTenantId(), $request->query('q'));
        $vehicles = array_map(function (array $v): array {
            $label = trim(implode(' ', array_filter([$v['year'] ?? null, $v['make'] ?? null, $v['model'] ?? null, $v['trim'] ?? null])));

            return ['vin' => $v['vin'] ?? '', 'label' => $label !== '' ? $label : ($v['vin'] ?? '')];
        }, $rows);

        return ApiResponse::success(['vehicles' => array_values(array_filter($vehicles, fn ($v) => $v['vin'] !== ''))]);
    }

    public function staff(Request $request): JsonResponse
    {
        if (! $this->staffAvailable()) {
            return ApiResponse::success(['employees' => []]);
        }
        $ctx = app(TenantContext::class);
        $rows = app(StaffDirectory::class)->listAssignable($ctx->activeTenantType(), $ctx->activeTenantId(), null, $request->query('q'));
        $employees = array_map(fn (array $e): array => ['id' => $e['id'], 'display_name' => $e['display_name'] ?? ''], $rows);

        return ApiResponse::success(['employees' => $employees]);
    }

    public function attach(Request $request, string $id): JsonResponse
    {
        [$targetType, $targetId] = $this->validated($request);
        $ctx = app(TenantContext::class);
        LookerStudioReport::query()->whereNull('deleted_at')->findOrFail($id);

        DB::transaction(function () use ($ctx, $id, $targetType, $targetId) {
            app(EntityReferenceService::class)->link(
                $ctx->activeTenantType(), $ctx->activeTenantId(),
                LookerRelation::SOURCE_TYPE, $id,
                $targetType, $targetId, self::RELATION_FOR[$targetType],
                $ctx->userId() !== '' ? $ctx->userId() : null,
            );
        });

        return ApiResponse::success(['linked' => true]);
    }

    public function detach(Request $request, string $id): JsonResponse
    {
        [$targetType, $targetId] = $this->validated($request);
        $ctx = app(TenantContext::class);

        DB::transaction(function () use ($ctx, $id, $targetType, $targetId) {
            app(EntityReferenceService::class)->unlink(
                $ctx->activeTenantType(), $ctx->activeTenantId(),
                LookerRelation::SOURCE_TYPE, $id,
                $targetType, $targetId, self::RELATION_FOR[$targetType],
            );
        });

        return ApiResponse::success(['unlinked' => true]);
    }

    /**
     * @return array{0: string, 1: string}  [targetType, normalized targetId]
     */
    private function validated(Request $request): array
    {
        $v = $request->validate([
            'targetType' => ['required', 'string', 'in:'.LookerRelation::INVENTORY_TARGET_TYPE.','.LookerRelation::STAFF_TARGET_TYPE],
            'targetId' => ['required', 'string', 'max:64'],
        ]);
        // Inventory keys on VIN — normalize to uppercase so link/unlink/lookup agree.
        $targetId = $v['targetType'] === LookerRelation::INVENTORY_TARGET_TYPE
            ? strtoupper(trim($v['targetId']))
            : trim($v['targetId']);

        return [$v['targetType'], $targetId];
    }
}
```

- [ ] **Step 4: Add the routes**

In `src/routes.php`, add the import after the existing controller imports:

```php
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\LinkTargetController;
```

and INSIDE the route group (after the existing `reports` routes, before the `admin` routes), add:

```php
    // Cross-plugin link targets (optional seams — empty when the sibling is disabled).
    Route::get('/link-targets/inventory', [LinkTargetController::class, 'inventory'])
        ->middleware('can:looker-studio.manage.rooftop')->name('link-targets.inventory');
    Route::get('/link-targets/staff', [LinkTargetController::class, 'staff'])
        ->middleware('can:looker-studio.manage.rooftop')->name('link-targets.staff');
    Route::post('/reports/{id}/links', [LinkTargetController::class, 'attach'])
        ->middleware('can:looker-studio.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.links.attach');
    Route::delete('/reports/{id}/links', [LinkTargetController::class, 'detach'])
        ->middleware('can:looker-studio.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.links.detach');
```

(These `/reports/{id}/links` paths do not collide with the existing `[0-9a-f-]{36}`-constrained `/reports/{id}` and `/reports/{id}/admin` routes.)

- [ ] **Step 5: Wire feed + destroy cleanup into `ReportController`**

Add imports to `src/Http/Controllers/ReportController.php`:

```php
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\Concerns\LinksReports;
```

and `use LinksReports;` inside the class body.

In `store()`, capture the context, and fire the feed AFTER commit. Replace the method body so it reads:

```php
    public function store(StoreReportRequest $r): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();

        $report = DB::transaction(function () use ($r, $uid) {
            AuditContext::tag('looker_studio.createReport');

            return LookerStudioReport::create([
                'name' => $r->name,
                'embed_url' => $r->embedUrl,
                'description' => $r->description,
                'category' => $r->category,
                'display_order' => (int) ($r->displayOrder ?? 0),
                'created_by' => $uid,
            ]);
        });

        $this->fireReportFeed($report, 'looker-studio.report.connected', "Report connected: {$report->name}", $ctx);

        return ApiResponse::success($this->present($report), 201);
    }
```

In `update()`, likewise capture `$ctx` and fire the feed after commit:

```php
    public function update(UpdateReportRequest $r, string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();

        $report = DB::transaction(function () use ($r, $id, $uid) {
            AuditContext::tag('looker_studio.updateReport');

            $report = LookerStudioReport::query()->whereNull('deleted_at')->lockForUpdate()->findOrFail($id);

            $report->update([
                'name' => $r->name,
                'embed_url' => $r->embedUrl,
                'description' => $r->description,
                'category' => $r->category,
                'display_order' => (int) ($r->displayOrder ?? $report->display_order),
                'edited_at' => now(),
                'edited_by_id' => $uid,
                'edit_count' => $report->edit_count + 1,
            ]);

            return $report;
        });

        $this->fireReportFeed($report, 'looker-studio.report.updated', "Report updated: {$report->name}", $ctx);

        return ApiResponse::success($this->present($report));
    }
```

In `destroy()`, call `unlinkAllEdges` inside the transaction after the soft-delete update:

```php
    public function destroy(Request $r, string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();

        DB::transaction(function () use ($r, $id, $uid, $ctx) {
            AuditContext::tag('looker_studio.softDeleteReport');

            $report = LookerStudioReport::query()->whereNull('deleted_at')->lockForUpdate()->findOrFail($id);

            $report->update([
                'deleted_at' => now(),
                'deleted_by_id' => $uid,
                'delete_reason' => $r->input('reason'),
            ]);

            $this->unlinkAllEdges($ctx, (string) $report->id);
        });

        return ApiResponse::success(['id' => $id]);
    }
```

- [ ] **Step 6: Write the failing linking test**

Create `tests/LookerStudioLinkingTest.php`:

```php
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

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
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
```

- [ ] **Step 7: Run — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/LookerStudioLinkingTest.php`
Expected: PASS (7 cases). Pre-flight: if a write errors `relation "entity_references" does not exist`, STOP and report a harness/dump gap. Also run `LookerStudioReportTest.php` for no regression.

```bash
git add src/Support/LookerRelation.php src/Http/Controllers/Concerns/LinksReports.php src/Http/Controllers/LinkTargetController.php src/routes.php src/Http/Controllers/ReportController.php tests/LookerStudioLinkingTest.php
git commit -m "feat(linking): LookerRelation + link targets + feed events + edge cleanup (Expand T1)"
```

---

### Task 2: `filter_param` migration + guided embed capture

**Files:**
- Create: `database/migrations/2026_08_05_000001_add_filter_param_to_looker_studio_reports.php`
- Modify: `src/Http/Requests/StoreReportRequest.php` (normalizer + `filterParam` rule)
- Modify: `src/Http/Controllers/ReportController.php` (`store`/`update` persist `filter_param`; `present()` returns it)
- Test: `tests/LookerStudioCaptureTest.php`

**Interfaces:**
- Consumes: nothing new. Produces: a `filter_param` column + `present()['filter_param']`; store/update accept a `filterParam` field; `embedUrl` accepts an iframe snippet or share link. `UpdateReportRequest extends StoreReportRequest {}` so it inherits both changes automatically.

- [ ] **Step 1: Write the additive migration**

Create `database/migrations/2026_08_05_000001_add_filter_param_to_looker_studio_reports.php`:

```php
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
```

- [ ] **Step 2: Write the failing capture/param test**

Create `tests/LookerStudioCaptureTest.php`:

```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

require_once __DIR__.'/ls_bootstrap.php';

const LSC_EMBED = 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1';
const LSC_SHARE = 'https://lookerstudio.google.com/reporting/abcdefabcdefabcdefab/page/p1';

it('persists a valid filterParam and returns it in the response', function () {
    $user = lsFeatureUser();

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_EMBED, 'filterParam' => 'ds_vin',
    ]);
    $res->assertCreated()->assertJsonPath('data.filter_param', 'ds_vin');

    $id = (string) $res->json('data.id');
    expect((string) LookerStudioReport::query()->whereKey($id)->value('filter_param'))->toBe('ds_vin');
});

it('rejects a filterParam with unsafe characters', function () {
    $user = lsFeatureUser();

    $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_EMBED, 'filterParam' => 'bad param!',
    ])->assertStatus(422);
});

it('accepts an iframe snippet and normalizes it to the embed src', function () {
    $user = lsFeatureUser();
    $snippet = '<iframe width="600" height="400" src="'.LSC_EMBED.'" frameborder="0"></iframe>';

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => $snippet,
    ]);
    $res->assertCreated()->assertJsonPath('data.embed_url', LSC_EMBED);
});

it('accepts a share link and rewrites it to the embed form', function () {
    $user = lsFeatureUser();

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_SHARE,
    ]);
    $res->assertCreated()->assertJsonPath('data.embed_url', LSC_EMBED);
});

it('still rejects a foreign-host iframe (the strict regex is the final gate)', function () {
    $user = lsFeatureUser();
    $snippet = '<iframe src="https://evil.example.com/embed/reporting/abcdefabcdefabcdefab/page/p1"></iframe>';

    $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => $snippet,
    ])->assertStatus(422);
});
```

- [ ] **Step 3: Run — expect FAIL** (`bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/LookerStudioCaptureTest.php`) — filterParam not persisted / snippet rejected.

- [ ] **Step 4: Add normalization + `filterParam` rule to `StoreReportRequest`**

In `src/Http/Requests/StoreReportRequest.php`, add the `filterParam` rule to `rules()`:

```php
            'filterParam' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
```

and add a normalizer + `prepareForValidation` (place the helper as a `public static` method so both requests and any future caller can reuse it; `UpdateReportRequest` inherits both since it extends this class):

```php
    /**
     * Guided capture: widen accepted INPUT (an <iframe> snippet or a share link) to the
     * canonical embed URL BEFORE the strict EMBED_URL_PATTERN validates it. The regex
     * stays the final security gate — a foreign host or malformed shape still fails.
     */
    public static function normalizeEmbedInput(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim($raw);
        if ($s === '') {
            return $s;
        }
        // 1. <iframe … src="…"> snippet → extract the src.
        if (stripos($s, '<iframe') !== false && preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $s, $m) === 1) {
            $s = trim($m[1]);
        }
        // 2. Share/report link (no /embed/) → rewrite to the embed form.
        $s = preg_replace(
            '#^(https://(?:lookerstudio|datastudio)\.google\.com)/reporting/#i',
            '$1/embed/reporting/',
            $s,
        );

        return $s;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('embedUrl')) {
            $this->merge(['embedUrl' => self::normalizeEmbedInput($this->input('embedUrl'))]);
        }
    }
```

- [ ] **Step 5: Persist `filter_param` in `ReportController`**

In `store()`'s `create([...])` array add:

```php
                'filter_param' => $r->filterParam,
```

In `update()`'s `$report->update([...])` array add:

```php
                'filter_param' => $r->filterParam,
```

In `present()`, add `filter_param` to the returned array:

```php
            'filter_param' => $r->filter_param,
```

- [ ] **Step 6: Run — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/LookerStudioCaptureTest.php`
Expected: PASS (5 cases). Also run `LookerStudioReportTest.php` + `LookerStudioMigrationsTest.php` for no regression (the migration adds a nullable column; existing assertions still hold).

```bash
git add database/migrations/2026_08_05_000001_add_filter_param_to_looker_studio_reports.php src/Http/Requests/StoreReportRequest.php src/Http/Controllers/ReportController.php tests/LookerStudioCaptureTest.php
git commit -m "feat(entry): filter_param column + guided embed capture (iframe/share-link) (Expand T2)"
```

---

### Task 3: Read exposure (`links[]` + `deepLinkUrl`) + widget drill-through

**Files:**
- Modify: `src/Http/Controllers/Concerns/LinksReports.php` (add `resolveLinkLabel` + `buildDeepLink`)
- Modify: `src/Http/Controllers/ReportController.php` (`list()`/remove `activeReports()`)
- Modify: `manifest.json` (widget `route`)
- Test: `tests/LookerStudioLinkReadTest.php`

**Interfaces:**
- Consumes: `EntityReferenceService::resolveManyForSources`, optional Inventory/Staff directories, `LookerRelation`. Produces: `GET /reports` rows each gain `links: [{targetType, targetId, relation, label|null, deepLinkUrl|null}]`.

- [ ] **Step 1: Write the failing read test**

Create `tests/LookerStudioLinkReadTest.php`:

```php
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
        public function lookup(string $t, string $i, string $id): ?array { return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops']; }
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
    expect($links->firstWhere('targetType', 'staff.employee')['label'])->toBe('Sam Steward');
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
```

- [ ] **Step 2: Run — expect FAIL** (`bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/LookerStudioLinkReadTest.php`) — no `links` key.

- [ ] **Step 3: Add `resolveLinkLabel` + `buildDeepLink` to the trait**

Append to the `LinksReports` trait in `src/Http/Controllers/Concerns/LinksReports.php` (inside the trait body):

```php
    /**
     * Resolve an edge's display label via the optional directory seams. Guarded —
     * returns null when the seam is unavailable or the target is gone. Accepts a
     * per-request cache array (by "type|id") so repeated targets resolve once.
     *
     * @param  array{target_type: string, target_id: string, relation: string}  $edge
     * @param  array<string, ?string>  $cache
     */
    protected function resolveLinkLabel(array $edge, TenantContext $ctx, array &$cache): ?string
    {
        $key = $edge['target_type'].'|'.$edge['target_id'];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        $label = null;

        if ($edge['target_type'] === LookerRelation::INVENTORY_TARGET_TYPE
            && class_exists(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class) && app()->bound(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class)) {
            $v = app(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class)->lookupByVin($tt, $tid, $edge['target_id']);
            $label = $v ? (trim(implode(' ', array_filter([$v['year'] ?? null, $v['make'] ?? null, $v['model'] ?? null, $v['trim'] ?? null]))) ?: ($v['vin'] ?? null)) : null;
        } elseif ($edge['target_type'] === LookerRelation::STAFF_TARGET_TYPE
            && class_exists(\Vctrs\Plugins\StaffHub\StaffDirectory::class) && app()->bound(\Vctrs\Plugins\StaffHub\StaffDirectory::class)) {
            $emp = app(\Vctrs\Plugins\StaffHub\StaffDirectory::class)->lookup($tt, $tid, $edge['target_id']);
            $label = $emp['display_name'] ?? null;
        }

        return $cache[$key] = $label;
    }

    /**
     * Build a Looker Studio deep link that opens the report pre-filtered by an entity.
     * Uses Looker's report-parameter mechanism: a `params` query holding a URL-encoded
     * JSON object {"<paramName>":"<value>"}. Query-merge-safe against embed_url.
     */
    protected function buildDeepLink(string $embedUrl, string $paramName, string $value): string
    {
        $json = json_encode([$paramName => $value], JSON_UNESCAPED_SLASHES);
        $sep = str_contains($embedUrl, '?') ? '&' : '?';

        return $embedUrl.$sep.'params='.rawurlencode((string) $json);
    }
```

Note: the trait already imports `TenantContext` and `LookerRelation` (from Task 1). Do NOT re-add imports.

- [ ] **Step 4: Rewrite `list()` + remove `activeReports()`**

In `src/Http/Controllers/ReportController.php`, add the imports (if not already present):

```php
use App\Support\EntityReferenceService;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;
```

Replace `list()` with:

```php
    public function list(): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $reports = LookerStudioReport::query()
            ->whereNull('deleted_at')
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $ids = $reports->pluck('id')->map(fn ($v) => (string) $v)->all();
        $edgeMap = app(EntityReferenceService::class)->resolveManyForSources(
            $ctx->activeTenantType(), $ctx->activeTenantId(), LookerRelation::SOURCE_TYPE, $ids,
        );

        $labelCache = [];
        $out = $reports->map(function (LookerStudioReport $rep) use ($edgeMap, $ctx, &$labelCache) {
            $row = $this->present($rep);
            $hasParam = $rep->filter_param !== null && $rep->filter_param !== '';
            $row['links'] = array_map(fn (array $edge): array => [
                'targetType' => $edge['target_type'],
                'targetId' => $edge['target_id'],
                'relation' => $edge['relation'],
                'label' => $this->resolveLinkLabel($edge, $ctx, $labelCache),
                'deepLinkUrl' => $hasParam
                    ? $this->buildDeepLink((string) $rep->embed_url, (string) $rep->filter_param, $edge['target_id'])
                    : null,
            ], $edgeMap[(string) $rep->id] ?? []);

            return $row;
        })->all();

        return ApiResponse::success(['reports' => $out]);
    }
```

Then DELETE the now-unused private `activeReports()` method (full purge — grep to confirm `list()` was its only caller before removing).

- [ ] **Step 5: Widget drill-through**

In `manifest.json`, add a `route` to the single widget entry so it becomes:

```json
    { "key": "looker-studio.reportCount", "title": "Looker Studio reports", "permission": "looker-studio.view.rooftop", "route": "/dashboard/plugins/vb-looker-studio/view" }
```

Do NOT bump the manifest `version` in this task (the final gate does that). Do NOT touch any core widget file.

- [ ] **Step 6: Run — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbLookerStudio/LookerStudioLinkReadTest.php`
Expected: PASS (2 cases). Also run `LookerStudioReportTest.php` for no regression (the reports read now carries `links` + `filter_param`; `assertJsonPath('data.reports.0.name', …)` still holds).

```bash
git add src/Http/Controllers/Concerns/LinksReports.php src/Http/Controllers/ReportController.php manifest.json tests/LookerStudioLinkReadTest.php
git commit -m "feat(linking): resolve link labels + deep links on reports read + widget drill-through (Expand T3)"
```

---

### Task 4: UI — capture hint + filter field + tag pickers/chips + Viewer badges + pre-filtered open

**Files:**
- Modify: `ui/entry.tsx`
- Modify: `ui/__tests__/entry.test.tsx`
- Build: regenerate `dist/entry.js` via `npm run build` (gitignored — NOT committed)

**Interfaces:**
- Consumes: `GET /link-targets/inventory` → `{vehicles:[{vin,label}]}`; `GET /link-targets/staff` → `{employees:[{id,display_name}]}`; `POST/DELETE /reports/{id}/links` `{targetType,targetId}`; each report from `/reports` now carries `links:[{targetType,targetId,relation,label,deepLinkUrl}]` and `filter_param`.

- [ ] **Step 1: Inspect the current UI + test idiom**

Re-read `ui/entry.tsx` — the `Report` interface (`:25-32`), `useReports()` (`:79-103`), `ListView` (`:121-213`, active-report iframe at `:198-211`), `ManageView` (`:216-373`, `startEdit`/`form`/`submit` + the edit form at `:333-368`). Re-read `ui/__tests__/entry.test.tsx` — the axios mock (`get` for reads; `post`/`put`/`delete` are `vi.fn()`), the `host.ui` component stubs, and `waitFor`/`flush`. Match the `R.createElement` idiom (no JSX), `apiGet`/`api.post`/`api.delete`. No new deps.

- [ ] **Step 2: Add failing vitest cases**

In `ui/__tests__/entry.test.tsx`, extend the `get` mock to answer `/link-targets/inventory` → `{vehicles:[{vin:'1HGCM82633A004352',label:'2021 Honda Accord EX'}]}` and `/link-targets/staff` → `{employees:[{id:'emp-1',display_name:'Sam Steward'}]}`, and add a report with `links` + `filter_param` to the `/reports` payload for the badge/deep-link cases. Add cases:
  - (a) a report whose `links` include an entry with a `label` renders that label as a badge in the ListView active panel;
  - (b) in ManageView edit mode, choosing an inventory vehicle from the picker issues `POST /reports/{id}/links` with `{targetType:'inventory.vehicle', targetId:'1HGCM82633A004352'}`;
  - (c) choosing a staff steward issues `POST` with `{targetType:'staff.employee', targetId:'emp-1'}`;
  - (d) the inventory/staff tag section is HIDDEN when its picker endpoint returns an empty list;
  - (e) when the active report has a link with a `deepLinkUrl`, activating the "open pre-filtered" affordance sets the rendered `<iframe>` `src` to that `deepLinkUrl`.

You may widen the test-file `Button` mock to forward passthrough props (e.g. `title`/`aria-label`/`data-testid`) if a case needs to find a control — confine that to the test mock, never production.

- [ ] **Step 3: Run vitest — expect FAIL** (`npm test`) — the new cases fail.

- [ ] **Step 4: Implement the UI**

- **`Report` interface** (`ui/entry.tsx:25-32`): add
  `links?: Array<{ targetType: string; targetId: string; relation: string; label: string | null; deepLinkUrl: string | null }>;`
  and `filter_param?: string | null;`.
- **ManageView form:** add `filterParam` to the `form` state (default `''`), populate it in `startEdit` from `r.filter_param ?? ''`, include it in the `submit` payload (`filterParam: form.filterParam || null`), and reset it in `resetForm`. Add a labelled optional `Filter parameter` `<input>` under the embed field with a hint ("Looker report URL-parameter name; linked reports open pre-filtered by it"). Update the Embed URL hint to mention that an `<iframe>` snippet or a share link is accepted.
- **ManageView tag sections (edit mode only):** when `editing` is set, render an Inventory section and a Staff section. Each: a `useState`-held option list fetched once via `apiGet('/link-targets/inventory'|'/link-targets/staff', api)` on mount/when `editing` changes; if the list is EMPTY, render NOTHING (the whole section is hidden — seam unavailable). A `<select>` of options → on choose, `api.post('/reports/'+editing.id+'/links', {targetType, targetId})` (inventory `targetId` = option `vin`; staff `targetId` = option `id`) then `reload()`. Show current tags read from `editing.links` filtered by relation (`about` for inventory, `stewarded_by` for staff) as removable chips → `api.delete('/reports/'+editing.id+'/links', {data:{targetType, targetId}})` then `reload()`. Give the picker `<select>` a stable testid (`link-select-inventory` / `link-select-staff`).
- **ListView badges + pre-filtered open:** in the active-report panel, render `active.links` (skip links whose `label` is null) as `Badge`s. For a link with a non-null `deepLinkUrl`, render a small "View for \<label\>" control; clicking it sets a `contextUrl` state that overrides the `<iframe> src` (default `active.embed_url`). Reset `contextUrl` to null when the active report changes.
- Keep everything client-side; no new dependencies; `R.createElement` throughout.

- [ ] **Step 5: Run vitest — expect PASS; then build**

Run: `npm test` → all pass. Then `npm run build` → succeeds (this repo has no `tsc`; the vite build is the compile gate). Confirm `git status` shows `dist/` untracked/ignored, NOT staged.

- [ ] **Step 6: Commit (source + test only, NOT dist)**

```bash
git add ui/entry.tsx ui/__tests__/entry.test.tsx
git commit -m "feat(ui): filter param + inventory/staff tag pickers + link badges + pre-filtered open (Expand T4)"
```

---

## Final gate (controller runs after T4 review is clean)

1. Bump `manifest.json` `version` 1.0.0 → **1.1.0**.
2. Prepend a `## [1.1.0]` CHANGELOG entry: **Added** (inventory-vehicle + staff-steward category-level entity links via guarded seams; `FeedEventRequested` on report connect/update; `links` + `deepLinkUrl` resolution on the reports read; contextual deep-link via the new `filter_param` + Looker `params` mechanism; guided embed capture — iframe snippet / share link; widget drill-through `route`) + **Changed** (the reports read now carries a `links` array + `filter_param` per report; the embed field accepts an iframe snippet or share link, normalized to the canonical embed URL before the unchanged strict validation). Commit `chore(release): vb-looker-studio v1.1.0 — contextual linking + guided capture (Expand)`.
3. Run the full suite: `bash scripts/test-in-app.sh` — expect green except any PROVEN-pre-existing failures (verify base-identical before accepting). Re-run signing tests (`SignedInstallBootTest`, `SigningByteCompatTest`) after the bump. Run `npm test` + `npm run build`.
4. Whole-branch Opus review over `main..HEAD` (`scripts/review-package $(git merge-base main HEAD) HEAD`). Then STOP for the batched owner Touchpoint 5 (build-zip + sign angusfox + publish v1.1.0). Do NOT merge/push/release.
