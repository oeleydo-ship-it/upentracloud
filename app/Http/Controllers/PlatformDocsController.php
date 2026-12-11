<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Inertia\Inertia;
use Inertia\Response;

class PlatformDocsController extends Controller
{
    public function index(PlatformSettings $settings): Response
    {
        return Inertia::render('docs/index', [
            'appName' => (string) $settings->get(PlatformSettingKey::AppName),
        ]);
    }
}
