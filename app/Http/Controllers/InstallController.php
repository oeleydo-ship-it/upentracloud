<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Domains\Platform\Actions\CompleteInstallation;
use App\Domains\Platform\Install\DatabaseStatus;
use App\Domains\Platform\Install\EnvironmentFile;
use App\Domains\Platform\Install\Requirements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * First-run setup wizard. Steps: `environment` (requirements + database details,
 * only for uploads without .env), `database` (configured but unreachable), `migrate`,
 * then `account` (app name + first super admin). EnsureInstalled 404s all of it once
 * the install is complete.
 */
class InstallController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function show(Requirements $requirements, DatabaseStatus $database): Response
    {
        $step = $this->step($database);

        return Inertia::render('install/index', [
            'step' => $step['step'],
            'databaseError' => $step['error'],
            'pendingMigrations' => $step['pending'],
            'requirements' => $step['step'] === 'environment' ? $requirements->checks() : [],
            'requirementsPass' => $step['step'] !== 'environment' || $requirements->passes(),
            'defaultAppName' => (string) config('app.name'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /** Saves the database details into a new .env (fresh uploads only). */
    public function environment(Request $request, Requirements $requirements): RedirectResponse
    {
        abort_unless((bool) config('install.needs_environment'), 404);
        abort_unless($requirements->passes(), 422, 'The server does not meet the requirements yet.');

        $validated = $request->validate([
            'db_driver' => ['required', Rule::in(['mysql', 'mariadb', 'pgsql'])],
            'db_host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]]+$/'],
            'db_port' => ['required', 'integer', 'between:1,65535'],
            'db_database' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'db_username' => ['required', 'string', 'max:64'],
            'db_password' => ['nullable', 'string', 'max:255'],
        ]);

        $db = [
            'driver' => (string) $validated['db_driver'],
            'host' => (string) $validated['db_host'],
            'port' => (int) $validated['db_port'],
            'database' => (string) $validated['db_database'],
            'username' => (string) $validated['db_username'],
            'password' => (string) ($validated['db_password'] ?? ''),
        ];

        $error = DatabaseStatus::probe($db);
        if ($error !== null) {
            throw ValidationException::withMessages(['db_host' => 'Could not connect: '.$error]);
        }

        try {
            EnvironmentFile::forApp()->write($db, (string) config('app.key'), $request->root());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['db_host' => $e->getMessage()]);
        }

        return redirect('/install');
    }

    /** Runs the migrations from the browser (no SSH on shared hosting). */
    public function migrate(DatabaseStatus $database): RedirectResponse
    {
        abort_unless($database->check()['status'] === DatabaseStatus::UNMIGRATED, 404);

        @set_time_limit(300);

        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (Throwable $e) {
            report($e);

            return redirect('/install')->withErrors(['migrate' => 'Migrations failed: '.mb_strimwidth($e->getMessage(), 0, 300, '…')]);
        }

        if (! file_exists(public_path('storage'))) {
            try {
                Artisan::call('storage:link');
            } catch (Throwable) {
                // Some shared hosts disable symlink(); public uploads aren't needed to sign in.
            }
        }

        return redirect('/install');
    }

    /** Creates the first super admin and finishes the install. */
    public function store(Request $request, CompleteInstallation $install, DatabaseStatus $database): SymfonyResponse
    {
        abort_unless($database->check()['status'] === DatabaseStatus::READY, 409, 'Finish the database step first.');

        /** @var array{app_name: string, name: string, email: string, password: string} $validated */
        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:60'],
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ]);

        $user = $install->handle([
            'app_name' => trim($validated['app_name']),
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        // Full page load, so the new app name reaches the page title.
        return Inertia::location(route('dashboard'));
    }

    /** @return array{step: string, error: string|null, pending: int} */
    private function step(DatabaseStatus $database): array
    {
        if ((bool) config('install.needs_environment')) {
            return ['step' => 'environment', 'error' => null, 'pending' => 0];
        }

        $status = $database->check();

        return [
            'step' => match ($status['status']) {
                DatabaseStatus::UNREACHABLE => 'database',
                DatabaseStatus::UNMIGRATED => 'migrate',
                default => 'account',
            },
            // Connection errors can name hosts and users; only show them when debugging.
            'error' => $status['error'] !== null && (bool) config('app.debug') ? $status['error'] : null,
            'pending' => $status['pending'],
        ];
    }
}
