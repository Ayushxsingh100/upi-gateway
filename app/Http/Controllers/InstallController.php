<?php

namespace App\Http\Controllers;

use App\Support\DeploymentUrl;
use App\Support\InstallationManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class InstallController extends Controller
{
    public function __construct(private InstallationManager $installer) {}

    public function index(Request $request)
    {
        try {
            $this->installer->ensureSetupState();
        } catch (\RuntimeException) {
            abort(503, 'The installation lock file could not be safely initialized due to file permissions. Please verify permissions in the storage directory.');
        }

        if (! $request->session()->has('installer.diagnostic_token')) {
            $request->session()->put('installer.diagnostic_token', bin2hex(random_bytes(16)));
        }

        $overview = $this->installer->getRequirementsOverview([], $request->server());
        $requirements = $overview['requirements'];
        $diagnostics = $this->installer->detectEnvironmentDiagnostics($request, $request->server());
        $failedChecks = collect($requirements)
            ->filter(fn (array $check) => ($check['required'] ?? true) && ! $check['pass'])
            ->pluck('name')
            ->values()
            ->all();

        if ($failedChecks !== []) {
            Log::warning('Installer server readiness checks failed', [
                'failed_checks' => $failedChecks,
                'php_sapi' => PHP_SAPI,
                'server_type' => $diagnostics['server_type'] ?? 'unknown',
            ]);
        }

        return view('install.index', [
            'overview' => $overview,
            'requirements' => $requirements,
            'summary' => $overview['summary'],
            'groups' => $overview['groups'],
            'allPassed' => $overview['allPassed'],
            'diagnostics' => $diagnostics,
        ]);
    }

    public function recheck(Request $request)
    {
        $submittedToken = $request->input('_token') ?? $request->header('X-CSRF-TOKEN');
        if (! is_string($submittedToken) || ! hash_equals((string) $request->session()->token(), $submittedToken)) {
            abort(403, 'Security session expired. Please refresh the page and try again.');
        }

        $overview = $this->installer->getRequirementsOverview([], $request->server());

        return response()->json([
            'ready' => $overview['allPassed'],
            'summary' => $overview['summary'],
            'groups' => $overview['groups'],
            'requirements' => $overview['requirements'],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function database(Request $request)
    {
        try {
            $this->installer->ensureSetupState();
        } catch (RuntimeException) {
            abort(503, 'Installer authorization storage is unavailable.');
        }
        $setupAuthorized = $this->installer->isRequestAuthorized($request);
        if ($setupAuthorized) {
            $readiness = $this->installer->verifyServerReadiness($request->server());
            if (! $readiness['ready'] || ! $this->installer->allRequirementsPassed([], $request->server())) {
                return redirect()->route('install.index');
            }
        }

        return view('install.database', [
            'detectedAppUrl' => $this->installer->detectApplicationUrl($request),
            'setupAuthorized' => $setupAuthorized,
        ]);
    }

    public function authorizeSetup(Request $request)
    {
        abort_unless($this->installer->allowsSetupTransport($request->server(), $request->url()), 403);
        abort_unless($this->installer->setupSessionStorageIsPrivate($request), 503, 'Installer session storage is unavailable.');
        try {
            $grant = $this->installer->authorizeOperator(
                $request->request->all()['setup_token'] ?? null,
                (string) $request->server('REMOTE_ADDR', '')
            );
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException) {
            abort(503, 'Installer authorization storage is unavailable.');
        }

        if ($grant === null) {
            return redirect()->route('install.database')
                ->withErrors(['setup_token' => 'The operator code is invalid or expired.']);
        }

        abort_unless($request->session()->regenerate(true), 503, 'The authorized setup session could not be created.');
        $request->session()->put(InstallationManager::OPERATOR_GRANT, $grant);

        return redirect()->route(
            $this->installer->verifySavedDatabaseConfiguration() ? 'install.migrate' : 'install.database'
        );
    }

    public function databaseSave(Request $request)
    {
        abort_unless($this->installer->isRequestAuthorized($request), 403);

        $readiness = $this->installer->verifyServerReadiness($request->server());
        if (! $readiness['ready'] || ! $this->installer->allRequirementsPassed([], $request->server())) {
            return redirect()->route('install.index')
                ->withErrors(['server_readiness' => $readiness['ready'] ? 'Resolve all failed requirements before proceeding.' : $readiness['message']]);
        }

        $data = $request->validate([
            'db_connection' => 'required|in:mysql',
            'db_host' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'db_port' => ['required', 'integer', 'between:1,65535'],
            'db_database' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_$-]+$/'],
            'db_username' => ['required', 'string', 'max:128', 'not_regex:/[\r\n]/'],
            'db_password' => ['nullable', 'string', 'max:512', 'not_regex:/[\r\n]/'],
            'app_url' => ['required', 'url:http,https', 'max:500'],
            'app_name' => ['required', 'string', 'max:100', 'not_regex:/[\r\n]/'],
        ]);

        $data['app_url'] = rtrim(trim($data['app_url']), '/');
        $oldInput = $request->only(['db_connection', 'db_host', 'db_port', 'db_database', 'db_username', 'app_url', 'app_name']);

        if (! DeploymentUrl::isAllowedProductionUrl($data['app_url'])) {
            return back()
                ->withErrors(['app_url' => 'Production installations must use HTTPS (e.g. https://yourdomain.com). Insecure HTTP is only permitted for local testing on 127.0.0.1 or localhost.'])
                ->withInput($oldInput);
        }

        if (! $this->installer->isAllowedDatabaseHost($data['db_host'])) {
            return back()
                ->withErrors(['db_host' => 'Database host must be local (127.0.0.1 or localhost) for security during web installation.'])
                ->withInput($oldInput);
        }

        try {
            $this->installer->testDatabaseConnection($data);
        } catch (Throwable) {
            return back()
                ->withErrors(['db_host' => 'Could not connect to the database. Check your credentials and try again.'])
                ->withInput($oldInput);
        }

        try {
            $this->installer->withAuthorizedSetup($request, function () use ($data): void {
                $this->installer->writeEnvironment($data);
                Artisan::call('config:clear');
            });
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Installer environment write failed', [
                'exception_type' => $e::class,
            ]);

            return back()
                ->withErrors(['app_name' => 'The environment configuration could not be saved. Check file permissions and try again.'])
                ->withInput($oldInput);
        }

        // The saved environment can change the session cookie or encryption key.
        // Require current operator proof under the saved configuration.
        $request->session()->forget(InstallationManager::OPERATOR_GRANT);
        $request->session()->regenerate(true);

        return redirect()->route('install.database');
    }

    public function migrate(Request $request)
    {
        abort_unless($this->installer->isRequestAuthorized($request), 403);

        try {
            DB::connection()->getPdo();
        } catch (Throwable) {
            return redirect()->route('install.database')->withErrors([
                'db_host' => 'Configure a working database connection before running migrations.',
            ]);
        }

        return view('install.migrate');
    }

    public function migrateRun(Request $request)
    {
        abort_unless($this->installer->isRequestAuthorized($request), 403);
        try {
            $exitCode = $this->installer->withAuthorizedSetup($request, fn () => Artisan::call('migrate', ['--force' => true]));

            if ($exitCode !== 0 || ! $this->installer->databaseIsMigrated()) {
                Log::error('Installer migration failed', [
                    'exit_code' => $exitCode,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Database migration failed. Check the application logs for details.',
                ], 500);
            }
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Installer migration failed', [
                'exception_type' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Database migration failed. Check the application logs for details.',
            ], 500);
        }

        session()->put('installer.migrated', true);

        return response()->json(['success' => true, 'output' => '']);
    }

    public function admin(Request $request)
    {
        abort_unless($this->installer->isRequestAuthorized($request), 403);

        if (! $this->installer->databaseIsMigrated()) {
            return redirect()->route('install.migrate')->withErrors([
                'database' => 'Run the database migrations before creating the administrator.',
            ]);
        }

        if ($this->installer->hasAdminUser()) {
            return redirect()->route('home');
        }

        return view('install.admin', [
            'diagnostics' => $this->installer->detectEnvironmentDiagnostics(request()),
            'serverReady' => $this->installer->allRequirementsPassed(),
        ]);
    }

    public function adminSave(Request $request)
    {
        abort_unless($this->installer->isRequestAuthorized($request), 403);
        if (! $this->installer->databaseIsMigrated()) {
            return redirect()->route('install.migrate')->withErrors([
                'database' => 'Run the database migrations before creating the administrator.',
            ]);
        }

        if ($this->installer->hasAdminUser()) {
            abort(409, 'An administrator already exists.');
        }

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(10)],
        ]);

        try {
            $this->installer->withAuthorizedSetup($request, function () use ($request): void {
                $this->installer->createAdminUser($request->name, $request->email, $request->password);
                $this->installer->markInstalled();
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'An administrator already exists.');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate') || $e->getCode() == 23000) {
                abort(409, 'An administrator already exists.');
            }
            Log::error('Installer administrator creation failed', ['exception_type' => $e::class]);
            abort(500, 'Could not complete administrator setup.');
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'already exists')) {
                abort(409, 'An administrator already exists.');
            }
            Log::error('Installer administrator setup failed', ['exception_type' => $e::class]);
            abort(500, 'Could not complete administrator setup.');
        } catch (Throwable $e) {
            Log::error('Installer administrator setup failed', ['exception_type' => $e::class]);
            abort(500, 'Could not complete administrator setup.');
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('installer.completed', true);

        Artisan::call('config:clear');

        return redirect()->route('install.done');
    }

    public function done(Request $request)
    {
        if (! $request->session()->pull('installer.completed', false)) {
            return redirect()->route('home');
        }

        return view('install.done', [
            'diagnostics' => $this->installer->detectEnvironmentDiagnostics($request),
            'serverReady' => $this->installer->allRequirementsPassed(),
        ]);
    }
}
