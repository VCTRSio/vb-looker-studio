<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Http\Controllers;

use App\Audit\AuditContext;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\Concerns\LinksReports;
use Vctrs\Plugins\VbLookerStudio\Http\Requests\ReorderReportsRequest;
use Vctrs\Plugins\VbLookerStudio\Http\Requests\StoreReportRequest;
use Vctrs\Plugins\VbLookerStudio\Http\Requests\UpdateReportRequest;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;

/**
 * JSON /api/v1/looker-studio surface for the extracted plugin. The former Inertia
 * index/manage render methods are gone — the plugin ships an ESM module UI that
 * fetches these enveloped endpoints via the @vctrs/plugin-ui client kit. Every
 * response is the canonical ApiResponse envelope; mutations that previously
 * returned back()/redirect() now return ApiResponse::success(...).
 */
class ReportController extends Controller
{
    use LinksReports;

    /**
     * GET /api/v1/looker-studio/reports — the active reports for this rooftop
     * (was Inertia index/manage). Tenant-scoped by the model's BelongsToTenant scope.
     */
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
                // The filter_param is a VEHICLE-dimension filter: a deep link pre-filters
                // the report to a VIN. So only inventory (`about`) edges get a deepLinkUrl.
                // Staff (`stewarded_by`) edges are ownership tags, not pre-filter links —
                // stuffing an employee id into the vehicle filter would be semantically wrong.
                'deepLinkUrl' => $hasParam && $edge['target_type'] === LookerRelation::INVENTORY_TARGET_TYPE
                    ? $this->buildDeepLink((string) $rep->embed_url, (string) $rep->filter_param, $edge['target_id'])
                    : null,
            ], $edgeMap[(string) $rep->id] ?? []);

            return $row;
        })->all();

        return ApiResponse::success(['reports' => $out]);
    }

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
                'filter_param' => $r->filterParam,
                'created_by' => $uid,
            ]);
        });

        $this->fireReportFeed($report, 'looker-studio.report.connected', "Report connected: {$report->name}", $ctx);

        return ApiResponse::success($this->present($report), 201);
    }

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
                'filter_param' => $r->filterParam,
                'edited_at' => now(),
                'edited_by_id' => $uid,
                'edit_count' => $report->edit_count + 1,
            ]);

            return $report;
        });

        $this->fireReportFeed($report, 'looker-studio.report.updated', "Report updated: {$report->name}", $ctx);

        return ApiResponse::success($this->present($report));
    }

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

    /**
     * Bulk-update display_order for a list of reports (drag-to-reorder).
     * Each update is tenant-scoped, so ids from another tenant are silently
     * ignored. Returns the number of ids submitted.
     */
    public function reorder(ReorderReportsRequest $r): JsonResponse
    {
        $order = $r->input('order', []);

        DB::transaction(function () use ($order) {
            AuditContext::tag('looker_studio.reorderReports');

            foreach ($order as $entry) {
                LookerStudioReport::query()
                    ->whereNull('deleted_at')
                    ->where('id', $entry['reportId'])
                    ->update([
                        'display_order' => (int) $entry['displayOrder'],
                        'updated_at' => now(),
                    ]);
            }
        });

        return ApiResponse::success(['reordered' => count($order)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(LookerStudioReport $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'description' => $r->description,
            'category' => $r->category,
            'embed_url' => $r->embed_url,
            'filter_param' => $r->filter_param,
            'display_order' => $r->display_order,
        ];
    }
}
