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
use App\Support\EntityType;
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

it('pins the on-disk entity-type strings the plugin writes', function () {
    expect(LookerRelation::SOURCE_TYPE)->toBe('vb-looker-studio.report')
        ->and(LookerRelation::INVENTORY_TARGET_TYPE)->toBe('inventory.vehicle')
        ->and(LookerRelation::STAFF_TARGET_TYPE)->toBe('staff.employee');
});

it('aliases the core EntityType registry for its target types', function () {
    expect(LookerRelation::INVENTORY_TARGET_TYPE)->toBe(EntityType::INVENTORY_VEHICLE)
        ->and(LookerRelation::STAFF_TARGET_TYPE)->toBe(EntityType::STAFF_EMPLOYEE)
        ->and(EntityType::isValid(LookerRelation::INVENTORY_TARGET_TYPE))->toBeTrue()
        ->and(EntityType::isValid(LookerRelation::STAFF_TARGET_TYPE))->toBeTrue();
});

it('keeps the plugin-owned source type out of the core registry', function () {
    // Source types are namespaced to this plugin; EntityType catalogs only the
    // shared cross-plugin nouns, so this one is correctly absent.
    expect(EntityType::isValid(LookerRelation::SOURCE_TYPE))->toBeFalse();
});
