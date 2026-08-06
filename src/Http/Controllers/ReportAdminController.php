<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Http\Controllers;

use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\Concerns\LinksReports;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

class ReportAdminController extends AdminController
{
    use LinksReports;

    /**
     * Admin soft-delete parity with ReportController::destroy: after the base
     * soft-delete succeeds, remove the report's entity_references edges so a
     * deleted report stops appearing in sibling plugins' forTarget reads.
     *
     * restore() (inherited from AdminController) does NOT re-create these edges, and
     * cannot: unlike spreadsheets' retained vault_document_id, a looker report carries
     * no per-link source column — the entity_references edges themselves were the only
     * store of the inventory/staff tags, so once unlinkAllEdges() drops them the tags are
     * unrecoverable in-plugin. A restored report comes back untagged; the operator must
     * re-link. This matches the spreadsheets inventory/staff restore precedent.
     */
    public function softDelete(Request $request, string $id): JsonResponse
    {
        $response = parent::softDelete($request, $id);
        $this->unlinkAllEdges(app(TenantContext::class), $id);

        return $response;
    }

    protected function model(): string
    {
        return LookerStudioReport::class;
    }

    protected function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    protected function permission(): string
    {
        return 'looker-studio.admin.manage.rooftop';
    }

    protected function procedurePrefix(): string
    {
        return 'looker-studio';
    }
}
