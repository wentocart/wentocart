<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Platform\Upgrade\PlatformMeta;
use App\Domain\Platform\Upgrade\PlatformUpgradeService;
use App\Domain\Platform\Upgrade\UpgradeBackupService;
use App\Domain\Security\AdminPath;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Finish upgrade": the page a merchant sees after copying new release files over their shop.
 *
 * The database is still the old version here, so this page uses no Inertia, no admin guard and no
 * models: the super admin's email and password are checked with a plain query on columns that every
 * release has. One click then makes a backup and applies the pending database updates.
 */
class FinishUpgradeController extends Controller
{
    public function show(Request $request): Response
    {
        if (! PlatformMeta::upgradePending()) {
            return redirect('/'.AdminPath::segment());
        }

        return $this->page($request);
    }

    public function run(Request $request, UpgradeBackupService $backups, PlatformUpgradeService $upgrades): Response
    {
        if (! PlatformMeta::upgradePending()) {
            return redirect('/'.AdminPath::segment());
        }
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');
        if ($email === '' || $password === '' || ! $this->isSuperAdmin($email, $password)) {
            return $this->page($request, 'That email and password do not match an active super admin.', 422);
        }

        $lock = Cache::lock('wento.finish-upgrade', 1800);
        if (! $lock->get()) {
            return $this->page($request, 'An upgrade is already running. Wait a few minutes, then reload this page.', 409);
        }
        @set_time_limit(0);
        try {
            $backup = null;
            if (! $request->boolean('skip_backup')) {
                try {
                    $backup = $backups->create();
                } catch (Throwable $e) {
                    return $this->page($request, 'The backup failed, so nothing was changed: '.$e->getMessage()
                        .' Free some disk space and try again, or tick "Continue without a backup" if you already have one.', 500);
                }
            }
            try {
                $result = $upgrades->apply();
            } catch (Throwable $e) {
                return $this->page($request, $e->getMessage()
                    .($backup ? ' Your backup is '.$backup['id'].'. Restore it from /wento-recovery.php with the token in storage/app/upgrades/backups/'.$backup['id'].'/recovery-credentials.txt.' : ''), 500);
            }
            Cache::forget('wento.upgrade_pending.'.PlatformMeta::codeVersion());

            return redirect('/'.AdminPath::segment().'/login')->with('success',
                'WentoCart is upgraded from '.$result['from'].' to '.$result['to'].'. Sign in to continue.'
                .($backup ? ' Backup: '.$backup['id'].'.' : ''));
        } finally {
            $lock->release();
        }
    }

    private function page(Request $request, string $error = '', int $status = 200): Response
    {
        $installed = '?';
        try {
            $installed = PlatformMeta::installedVersion();
        } catch (Throwable) {
        }

        return response()->view('admin.finish-upgrade', [
            'from' => $installed,
            'to' => PlatformMeta::codeVersion(),
            'error' => $error,
            'email' => (string) $request->input('email', ''),
            'action' => '/'.AdminPath::segment().'/finish-upgrade',
        ], $status)->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    /** Plain query, columns present since 1.0.0: admins.email/password/is_enabled, roles.slug, admin_role. */
    private function isSuperAdmin(string $email, string $password): bool
    {
        try {
            $admin = DB::table('admins')->whereRaw('LOWER(email) = ?', [$email])->first(['id', 'password', 'is_enabled']);
            if (! $admin || ! (bool) $admin->is_enabled || ! Hash::check($password, (string) $admin->password)) {
                return false;
            }
            if (! Schema::hasTable('admin_role') || ! Schema::hasTable('roles')) {
                return false;
            }

            return DB::table('admin_role')
                ->join('roles', 'roles.id', '=', 'admin_role.role_id')
                ->where('admin_role.admin_id', $admin->id)
                ->where('roles.slug', 'super_admin')
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
