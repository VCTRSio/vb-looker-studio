<?php

declare(strict_types=1);

/**
 * THE proof: the shipping Looker Studio plugin, packaged and SIGNED with the real
 * VCTRS first-party key, installs into the app, boots its server code, serves an
 * enveloped JSON route over HTTP, and creates its schema.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is
 * mounted read-only at env LS_SRC; the keypair comes from env LS_PRIV / LS_PUB —
 * never hardcoded, never committed.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/ls_bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-looker-studio'));
});

it('installs the signed vb-looker-studio, boots it, serves an enveloped route and creates its schema', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('LS_PRIV'))->not->toBeFalse();
    expect(is_dir(lsSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = lsBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    lsInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-looker-studio')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-looker-studio'))->toBeTrue();

    // Migrations ran: the reports table exists.
    expect(Schema::hasTable('looker_studio_reports'))->toBeTrue();

    // A session-authed enveloped read route resolves (200 + {status:success}),
    // proving src/routes.php loaded — NOT the 404 the vb-native spike caught.
    $this->actingAs($user)
        ->getJson('/api/v1/looker-studio/reports')
        ->assertOk()
        ->assertJsonPath('status', 'success');
});
