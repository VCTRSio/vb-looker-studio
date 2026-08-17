<?php

declare(strict_types=1);

/**
 * Relation-vocabulary guard.
 *
 * LookerRelation's relation constants ALIAS core App\Support\EntityRelation (Track-B S1
 * promoted this vocabulary). The literal assertions below are the ones that matter: they
 * pin the WIRE values written to entity_references.relation, so the alias can never
 * silently rewrite stored edges if core's constant values are ever changed. The
 * identity assertions document that the alias is in place.
 *
 * EntityReferenceService::link() does NOT validate against the registry, so nothing at
 * runtime enforces this — the guard is the enforcement.
 */

use App\Support\EntityRelation;
use Vctrs\Plugins\VbLookerStudio\Support\LookerRelation;

require_once __DIR__.'/ls_bootstrap.php';

beforeEach(function () {
    lsInstallSignedAndBoot(lsBindTenant(pluginTestUser()->id));
});

it('pins the on-disk relation strings the plugin writes', function () {
    expect(LookerRelation::ABOUT)->toBe('about')
        ->and(LookerRelation::STEWARDED_BY)->toBe('stewarded_by');
});

it('aliases the core EntityRelation vocabulary', function () {
    expect(LookerRelation::ABOUT)->toBe(EntityRelation::ABOUT)
        ->and(LookerRelation::STEWARDED_BY)->toBe(EntityRelation::STEWARDED_BY);
});

it('uses relations core recognises as valid', function () {
    expect(EntityRelation::isValid(LookerRelation::ABOUT))->toBeTrue()
        ->and(EntityRelation::isValid(LookerRelation::STEWARDED_BY))->toBeTrue();
});

it('keeps the entity-type constants plugin-local (core has no registry for them)', function () {
    expect(LookerRelation::SOURCE_TYPE)->toBe('vb-looker-studio.report')
        ->and(LookerRelation::INVENTORY_TARGET_TYPE)->toBe('inventory.vehicle')
        ->and(LookerRelation::STAFF_TARGET_TYPE)->toBe('staff.employee');
});
