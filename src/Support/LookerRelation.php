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
