<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbLookerStudio\Support;

use App\Support\EntityRelation;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges.
 * The relation constants now ALIAS core App\Support\EntityRelation, which promoted
 * this vocabulary in Track-B S1. The promoted values are byte-identical to the
 * strings already stored in entity_references.relation, so aliasing is a no-op on
 * disk — source cleanliness only. link() still does not validate against the core
 * registry; this is a canonical vocabulary, not a gate.
 *
 * The *_TYPE constants stay plugin-local: they are entity-type identifiers, not
 * relations, and core has no registry for them. (No vault relation — looker-studio
 * has no document concept.)
 */
final class LookerRelation
{
    public const SOURCE_TYPE = 'vb-looker-studio.report';

    /** report → an inventory vehicle it is about (target_id = VIN). */
    public const ABOUT = EntityRelation::ABOUT;
    public const INVENTORY_TARGET_TYPE = 'inventory.vehicle';

    /** report → the staff employee who stewards it (target_id = employee id). */
    public const STEWARDED_BY = EntityRelation::STEWARDED_BY;
    public const STAFF_TARGET_TYPE = 'staff.employee';
}
