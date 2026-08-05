<?php

declare(strict_types=1);

use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

require_once __DIR__.'/ls_bootstrap.php';

const LSC_EMBED = 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1';
const LSC_SHARE = 'https://lookerstudio.google.com/reporting/abcdefabcdefabcdefab/page/p1';

it('persists a valid filterParam and returns it in the response', function () {
    $user = lsFeatureUser();

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_EMBED, 'filterParam' => 'ds_vin',
    ]);
    $res->assertCreated()->assertJsonPath('data.filter_param', 'ds_vin');

    $id = (string) $res->json('data.id');
    expect((string) LookerStudioReport::query()->whereKey($id)->value('filter_param'))->toBe('ds_vin');
});

it('rejects a filterParam with unsafe characters', function () {
    $user = lsFeatureUser();

    $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_EMBED, 'filterParam' => 'bad param!',
    ])->assertStatus(422);
});

it('accepts an iframe snippet and normalizes it to the embed src', function () {
    $user = lsFeatureUser();
    $snippet = '<iframe width="600" height="400" src="'.LSC_EMBED.'" frameborder="0"></iframe>';

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => $snippet,
    ]);
    $res->assertCreated()->assertJsonPath('data.embed_url', LSC_EMBED);
});

it('accepts a share link and rewrites it to the embed form', function () {
    $user = lsFeatureUser();

    $res = $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => LSC_SHARE,
    ]);
    $res->assertCreated()->assertJsonPath('data.embed_url', LSC_EMBED);
});

it('still rejects a foreign-host iframe (the strict regex is the final gate)', function () {
    $user = lsFeatureUser();
    $snippet = '<iframe src="https://evil.example.com/embed/reporting/abcdefabcdefabcdefab/page/p1"></iframe>';

    $this->actingAs($user)->postJson('/api/v1/looker-studio/reports', [
        'name' => 'Sales', 'embedUrl' => $snippet,
    ])->assertStatus(422);
});
