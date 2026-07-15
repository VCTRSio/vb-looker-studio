<?php

namespace Vctrs\Plugins\VbLookerStudio;

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\PluginModule;
use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbLookerStudio\Models\LookerStudioReport;

class LookerStudioServiceProvider implements PluginModule
{
    public function __construct(private readonly PluginManifest $manifest, private readonly string $dir) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        AuditableRegistry::register(LookerStudioReport::class);
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            'looker-studio.reportCount' => [
                'looker-studio.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Looker Studio reports',
                        'value' => LookerStudioReport::query()->whereNull('deleted_at')->count(),
                    ],
                ],
            ],
        ];
    }

    public function permissions(): array
    {
        return [];
    }
}
