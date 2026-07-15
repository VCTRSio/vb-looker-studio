<?php

namespace Vctrs\Plugins\VbLookerStudio\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Carbon\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $name
 * @property string|null $description
 * @property string|null $category
 * @property string $embed_url
 * @property int $display_order
 * @property string $created_by
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by_id
 * @property string|null $delete_reason
 * @property Carbon|null $edited_at
 * @property string|null $edited_by_id
 * @property int $edit_count
 */
class LookerStudioReport extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'looker_studio_reports';

    protected $casts = [
        'display_order' => 'integer',
    ];
}
