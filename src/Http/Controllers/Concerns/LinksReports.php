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
