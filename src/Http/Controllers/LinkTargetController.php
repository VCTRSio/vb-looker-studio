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
use Illuminate\Validation\ValidationException;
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

        // Shape validation (validated()) only proves the id is well-formed. Confirm it
        // actually resolves in its sibling directory so a manage-gated direct API call
        // cannot create an edge to a bogus id (which would later resolve to a null label).
        // An unavailable seam 422s too, rather than persisting an unresolvable edge.
        $this->assertTargetExists($ctx, $targetType, $targetId);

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

    /**
     * Confirm the target id resolves in its sibling directory (and that the seam is
     * available). Throws a 422 ValidationException otherwise — never persists an edge
     * to an id that no directory can resolve.
     */
    private function assertTargetExists(TenantContext $ctx, string $targetType, string $targetId): void
    {
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();

        if ($targetType === LookerRelation::INVENTORY_TARGET_TYPE) {
            if (! $this->inventoryAvailable()) {
                throw ValidationException::withMessages(['targetId' => 'Inventory directory is unavailable.']);
            }
            if (app(InventoryDirectory::class)->lookupByVin($tt, $tid, $targetId) === null) {
                throw ValidationException::withMessages(['targetId' => 'No inventory vehicle matches that VIN.']);
            }
        } elseif ($targetType === LookerRelation::STAFF_TARGET_TYPE) {
            if (! $this->staffAvailable()) {
                throw ValidationException::withMessages(['targetId' => 'Staff directory is unavailable.']);
            }
            if (app(StaffDirectory::class)->lookup($tt, $tid, $targetId) === null) {
                throw ValidationException::withMessages(['targetId' => 'No staff employee matches that id.']);
            }
        }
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
     * @return array{0: string, 1: string} [targetType, normalized targetId]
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
