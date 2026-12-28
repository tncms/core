<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials;

/**
 * Boots disposable applications on a file SQLite database so a test can switch between a
 * normal-context process and a recovery-context process (an independent application
 * initialization) on the same data, as two real processes would.
 */
trait RecoveryHarness
{
    protected string $dbFile = '';

    protected array $envBackup = [];

    protected string $password = 'Recovery-Test-Pass-1!';

    protected function triggerFile(): string
    {
        return dirname(__DIR__, 4).DIRECTORY_SEPARATOR.RecoveryContext::TRIGGER_FILE;
    }

    protected function startRecoveryHarness(): void
    {
        $this->dbFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-rec-'.bin2hex(random_bytes(5)).'.sqlite';
        touch($this->dbFile);
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile, 'TN_CMS_INSTALLED' => 'false', 'APP_URL' => 'http://recovery.test'] as $k => $v) {
            $this->envBackup[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
            putenv($k.'='.$v);
        }
        @unlink($this->triggerFile());
        RecoveryContext::forceForTesting('none');
    }

    protected function stopRecoveryHarness(): void
    {
        @unlink($this->triggerFile());
        RecoveryContext::forceForTesting(null);
        foreach ($this->envBackup as $k => [$env, $server, $put]) {
            if ($env === null) { unset($_ENV[$k]); } else { $_ENV[$k] = $env; }
            if ($server === null) { unset($_SERVER[$k]); } else { $_SERVER[$k] = $server; }
            putenv($put === false ? $k : $k.'='.$put);
        }
        if ($this->dbFile !== '') {
            @unlink($this->dbFile);
        }
    }

    protected function migrateFresh(): void
    {
        $code = Artisan::call('migrate:fresh', ['--force' => true]);
        if ($code !== 0 || ! \Illuminate\Support\Facades\Schema::hasTable('cms_settings')) {
            throw new \RuntimeException('migrate:fresh failed ('.$code.'): '.substr(Artisan::output(), -2000));
        }
        app('cms.permission')->syncDefaults();
    }

    protected function superAdmin(string $email = 'owner@recovery.test'): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => Hash::make($this->password)]);
        \Tests\Support\SuperAdminFixture::grant($user);

        return $user->fresh();
    }

    /** @return list<string> */
    protected function kitFor(User $user): array
    {
        return app(RecoveryCredentials::class)->issue($user, \TheNguyen\CMS\Security\SystemContext::console('phpunit'));
    }

    protected function markInstalled(): void
    {
        $_ENV['TN_CMS_INSTALLED'] = $_SERVER['TN_CMS_INSTALLED'] = 'true';
        putenv('TN_CMS_INSTALLED=true');
    }

    /** Start a new recovery-context process: trigger file present, independent boot. */
    protected function enterRecoveryProcess(string $trigger = 'incident-1'): void
    {
        file_put_contents($this->triggerFile(), $trigger);
        RecoveryContext::forceForTesting('http');
        $this->markInstalled();
        $this->refreshApplication();
    }

    /** Start a new normal-context process (trigger removed unless kept). */
    protected function enterNormalProcess(bool $keepTrigger = false): void
    {
        if (! $keepTrigger) {
            @unlink($this->triggerFile());
        }
        RecoveryContext::forceForTesting('none');
        $this->markInstalled();
        $this->refreshApplication();
    }

    protected function preToken(): string
    {
        $r = $this->get('/tncms-recovery/login');
        $r->assertOk();
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'tncms_recovery_pre');

        return (string) $cookie?->getValue();
    }

    protected function recoveryLogin(string $email, string $password, string $code, ?string $ip = null): TestResponse
    {
        $pre = $this->preToken();

        return $this->withUnencryptedCookies(['tncms_recovery_pre' => $pre])
            ->withHeaders(['Origin' => 'http://recovery.test'])
            ->withServerVariables($ip === null ? [] : ['REMOTE_ADDR' => $ip])
            ->post('/tncms-recovery/login', ['_token' => $pre, 'email' => $email, 'password' => $password, 'code' => $code]);
    }

    protected function sessionCookie(TestResponse $r): ?string
    {
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'tncms_recovery' && $c->getValue() !== '');

        return $cookie?->getValue();
    }

    protected function csrf(string $token): string
    {
        return \TheNguyen\CMS\FaultIsolation\Recovery\RecoverySessions::csrfFor($token);
    }

    protected function recoveryPost(string $path, string $token, array $data = []): TestResponse
    {
        return $this->withUnencryptedCookies(['tncms_recovery' => $token])
            ->withHeaders(['Origin' => 'http://recovery.test'])
            ->post($path, ['_token' => $this->csrf($token)] + $data);
    }

    protected function recoveryGet(string $path, string $token): TestResponse
    {
        return $this->withUnencryptedCookies(['tncms_recovery' => $token])->get($path);
    }
}
