<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Http\Controllers;

use Vctrs\Plugins\VbLookerStudio\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

class ReportAdminController extends AdminController
{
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
