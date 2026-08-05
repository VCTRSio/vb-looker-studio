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
}
