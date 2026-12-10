<?php

declare(strict_types=1);

namespace Tests\Feature\Installer;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use TheNguyen\CMS\Http\Controllers\InstallController;

/**
 * On a genuine fresh install no database is connected until commit, so
 * the admin step must validate the e-mail's identity form without querying a users table (it returned
 * HTTP 500 before the fix).
 */
final class InstallerAdminStepTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The pre-commit state of a fresh extract: the default connection points at nothing.
        config([
            'database.connections.h1_unconfigured' => ['driver' => 'sqlite', 'database' => sys_get_temp_dir().'/tncms-h1-absent-'.getmypid().'/none.sqlite', 'prefix' => ''],
            'database.default' => 'h1_unconfigured',
        ]);
        DB::purge('h1_unconfigured');
        session(['install.db' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'not_connected_yet']]);
    }

    private function submit(string $email): mixed
    {
        $request = Request::create('/install/admin', 'POST', [
            'name' => 'Fresh Admin', 'email' => $email, 'password' => 'a-long-test-pass', 'password_confirmation' => 'a-long-test-pass',
        ]);

        return app(InstallController::class)->storeAdmin($request);
    }

    #[Test]
    public function a_fresh_install_admin_step_proceeds_without_a_connected_database(): void
    {
        $response = $this->submit('owner@example.test');

        $this->assertSame(route('cms.install.review'), $response->getTargetUrl());
        $this->assertSame('owner@example.test', session('install.admin.email'));
    }

    #[Test]
    public function the_database_step_rejects_a_value_that_would_span_env_lines(): void
    {
        $fields = ['app_name' => 'TN CMS', 'app_url' => 'http://localhost', 'app_timezone' => 'UTC', 'default_language' => 'en', 'admin_path' => 'admin',
            'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_database' => 'tn', 'db_username' => 'root', 'db_password' => ''];

        $hostile = ['app_name' => "Shop\nAPP_URL=http://evil.test", 'db_database' => "tn\r\nTN_CMS_INSTALLED=false", 'db_password' => "p\0w",
            'admin_path' => "admin\n", 'db_port' => "3306\n"];
        foreach ($hostile as $key => $value) {
            try {
                app(InstallController::class)->storeDatabase(Request::create('/install/database', 'POST', [$key => $value] + $fields));
                $this->fail("$key accepted a control character");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
    }

    #[Test]
    public function the_database_step_still_accepts_special_characters_and_unicode(): void
    {
        $request = Request::create('/install/database', 'POST', ['app_name' => 'Cửa hàng "Sách" #1', 'app_url' => 'http://localhost', 'app_timezone' => 'UTC',
            'default_language' => 'en', 'admin_path' => 'admin', 'db_host' => '127.0.0.1', 'db_port' => '1', 'db_database' => 'tn',
            'db_username' => 'root', 'db_password' => 'p@ss "w$rd" #1 ü\\x']);

        // Past validation: the (closed-port) connection test is what turns it back.
        app(InstallController::class)->storeDatabase($request);

        $this->assertTrue(session()->has('db_error'));
    }

    #[Test]
    public function the_identity_form_is_still_enforced(): void
    {
        $this->expectException(ValidationException::class);
        $this->submit('ówner@example.test');
    }
}
