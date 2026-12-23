<?php

namespace App\Http\Controllers\Installer;

use App\Domain\Installer\ExposedFilesCheck;
use App\Domain\Installer\Models\ShopUrl;
use App\Domain\Security\AdminPath;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class InstalledController extends Controller
{
    /** The exposed-files warning is shown to the public only right after install. */
    private const FRESH_SECONDS = 3600;

    public function __invoke(Request $request): View
    {
        $live = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');
        $configured = rtrim((string) config('app.url'), '/');
        $shop = ($configured !== '' && ShopUrl::sameServingOrigin($configured, $live))
            ? $configured
            : $live;

        $isAdmin = $this->isAdmin();
        $segment = AdminPath::segment();
        // A custom admin address is a secret: this page is public, so only a
        // signed-in admin sees it. The default /admin is no secret.
        $showAdmin = $segment === 'admin' || $isAdmin;

        $exposed = [];
        if ($isAdmin || $this->freshlyInstalled()) {
            $exposed = ExposedFilesCheck::exposedLabels(ExposedFilesCheck::lastResult());
        }

        return view('installed', [
            'name' => (string) config('wento.name'),
            'shopUrl' => $shop.'/',
            'adminUrl' => $showAdmin ? $shop.'/'.$segment.'/login' : null,
            'exposedFiles' => $exposed,
            'exposedFix' => ExposedFilesCheck::fixMessage(),
        ]);
    }

    private function isAdmin(): bool
    {
        try {
            return auth('admin')->check();
        } catch (Throwable) {
            return false;
        }
    }

    private function freshlyInstalled(): bool
    {
        $lock = (string) config('wento.lock_path');
        $time = $lock !== '' && is_file($lock) ? (int) @filemtime($lock) : 0;

        return $time > 0 && (time() - $time) <= self::FRESH_SECONDS;
    }
}
