<?php

namespace Tests\Feature\Host;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HostSetupTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/hk-host-'.uniqid();
        File::ensureDirectoryExists($this->tmp.'/public_html');
        File::put($this->tmp.'/public_html/index.html', 'default page');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_symlink_mode_points_the_document_root_at_the_app_and_keeps_the_old_one(): void
    {
        $this->artisan('hk:host-setup', ['--public-html' => $this->tmp.'/public_html'])->assertSuccessful();

        $this->assertTrue(is_link($this->tmp.'/public_html'));
        $this->assertSame(realpath(public_path()), realpath($this->tmp.'/public_html'));
        $aside = glob($this->tmp.'/public_html.default-*');
        $this->assertCount(1, $aside);
        $this->assertSame('default page', file_get_contents($aside[0].'/index.html'));

        // running again changes nothing
        $this->artisan('hk:host-setup', ['--public-html' => $this->tmp.'/public_html'])->assertSuccessful();
        $this->assertCount(1, glob($this->tmp.'/public_html.default-*'));
    }

    public function test_copy_mode_copies_public_files_and_boots_the_app_from_its_folder(): void
    {
        $this->artisan('hk:host-setup', ['--public-html' => $this->tmp.'/public_html', '--copy' => true])->assertSuccessful();

        $index = (string) file_get_contents($this->tmp.'/public_html/index.php');
        $this->assertStringContainsString(var_export(base_path(), true), $index);
        $this->assertStringContainsString('usePublicPath(__DIR__)', $index);
        $this->assertFileExists($this->tmp.'/public_html/.htaccess');
        $this->assertFalse(is_link($this->tmp.'/public_html'));
    }

    public function test_storage_route_serves_public_files_but_never_outside_the_disk(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('covers/a.jpg', 'JPEG');

        $this->get('/storage/covers/a.jpg')->assertOk();
        $this->get('/storage/covers/missing.jpg')->assertNotFound();
        $this->get('/storage/..%2F..%2F.env')->assertNotFound();
    }

    public function test_make_admin_reads_the_password_from_a_file_and_deletes_it(): void
    {
        $file = $this->tmp.'/admin-pass.txt';
        File::put($file, "a-strong-pass-123\n");

        $this->artisan('hk:make-admin', ['email' => 'boss@example.com', '--name' => 'مدیر', '--password-file' => $file])->assertSuccessful();

        $this->assertFileDoesNotExist($file);
        $user = User::where('email', 'boss@example.com')->firstOrFail();
        $this->assertSame('super', $user->role);
        $this->assertTrue(Hash::check('a-strong-pass-123', $user->password));

        // a missing file fails cleanly; a short password is refused (and the file still removed)
        $this->artisan('hk:make-admin', ['email' => 'x@example.com', '--password-file' => $this->tmp.'/nope.txt'])->assertFailed();
        File::put($file, 'short');
        $this->artisan('hk:make-admin', ['email' => 'x@example.com', '--password-file' => $file])->assertFailed();
        $this->assertFileDoesNotExist($file);
    }
}
