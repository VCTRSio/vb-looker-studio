<?php

use App\Plugins\PluginManifest;
use Vctrs\Plugins\VbLookerStudio\LookerStudioServiceProvider;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

require_once __DIR__.'/ls_bootstrap.php';

// vb-looker-studio is an EXTERNAL uploaded plugin — NOT in base_path('plugins'); its
// manifest + src live at the read-only LS_SRC mount. Build the provider directly from
// the mounted source. Install + boot first so the plugin table exists and the tenant is
// bound (the widget resolver queries the DB).
beforeEach(function () {
    lsInstallSignedAndBoot(lsBindTenant(pluginTestUser('rooftop_owner')->id));
});

function lookerProvider(): LookerStudioServiceProvider
{
    $dir = lsSrc();
    $manifest = PluginManifest::fromArray(json_decode((string) file_get_contents($dir.'/manifest.json'), true));

    return new LookerStudioServiceProvider($manifest, $dir);
}

it('exposes the reportCount widget with the view permission', function () {
    expect(array_keys(lookerProvider()->widgets()))->toContain('looker-studio.reportCount');
});

it('reportCount returns a metric counting non-deleted reports', function () {
    $u = pluginTestUser('rooftop_owner');

    LookerStudioReport::create(['tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Live', 'embed_url' => 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1',
        'created_by' => $u->id]);
    LookerStudioReport::create(['tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Gone', 'embed_url' => 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p2',
        'created_by' => $u->id, 'deleted_at' => now()]);

    [$perm, $fn] = lookerProvider()->widgets()['looker-studio.reportCount'];
    $w = $fn();

    expect($perm)->toBe('looker-studio.view.rooftop')
        ->and($w['type'])->toBe('metric')
        ->and($w['payload']['label'])->toBe('Looker Studio reports')
        ->and($w['payload']['value'])->toBe(1);   // soft-deleted row excluded
});

it('includes the looker-studio nav item', function () {
    expect(array_column(lookerProvider()->navItems(), 'key'))->toContain('looker-studio');
});
