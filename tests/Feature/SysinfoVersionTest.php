<?php

namespace Tests\Feature;

use App\Models\InstanceState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * `/api/sysinfo_ver` must change whenever the server's copy of the fleet may be stale.
 *
 * The client compares the string with `==` and skips its sysinfo upload while it is unchanged
 * (`sync.rs:202-220`), so a value that only tracks the application version would keep clients
 * quiet after a restart or a database restore.
 */
class SysinfoVersionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        File::delete($this->markerPath());
    }

    protected function tearDown(): void
    {
        File::delete($this->markerPath());

        parent::tearDown();
    }

    public function test_sysinfo_ver_is_the_version_plus_an_instance_nonce(): void
    {
        $value = $this->read();

        $this->assertMatchesRegularExpression(
            '/^'.preg_quote((string) config('app.version'), '/').'-[a-z0-9]{24}$/',
            $value,
        );
        // The client sends this through its own HTTP stack and compares it verbatim; whitespace or
        // a trailing newline would make every comparison fail and re-upload forever.
        $this->assertSame(trim($value), $value);
        $this->assertStringNotContainsString("\n", $value);
    }

    public function test_the_value_is_stable_across_requests(): void
    {
        $this->assertSame($this->read(), $this->read());
    }

    public function test_a_restart_rotates_the_nonce(): void
    {
        $before = $this->read();

        // What the container entrypoint does on every start.
        $this->writeMarker('v1-1700000000-deadbeef');

        $after = $this->read();

        $this->assertNotSame($before, $after);
        $this->assertStringStartsWith((string) config('app.version').'-', $after);
        $this->assertSame('v1-1700000000-deadbeef', (string) InstanceState::query()->find(1)?->boot_marker);
    }

    public function test_a_restored_database_rotates_the_nonce(): void
    {
        // A row that was current when the backup was taken: its marker cannot match the volume.
        InstanceState::query()->create([
            'id' => 1,
            'nonce' => 'restoredfrombackupnonce01',
            'boot_marker' => 'v1-1600000000-fromthebackup',
            'rotated_at' => now()->subDay(),
        ]);
        $this->writeMarker('v1-1700000000-currentvolume');

        $value = $this->read();

        $this->assertStringNotContainsString('restoredfrombackupnonce01', $value);
        $this->assertSame('v1-1700000000-currentvolume', (string) InstanceState::query()->find(1)?->boot_marker);
    }

    public function test_the_rotate_command_forces_a_new_value(): void
    {
        $before = $this->read();

        $this->artisan('rustdesk:instance:rotate')->assertSuccessful();

        $this->assertNotSame($before, $this->read());
    }

    private function read(): string
    {
        $response = $this->post('/api/sysinfo_ver');

        $response->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        return (string) $response->getContent();
    }

    private function markerPath(): string
    {
        return storage_path('app/.boot-marker');
    }

    private function writeMarker(string $value): void
    {
        File::ensureDirectoryExists(dirname($this->markerPath()));
        File::put($this->markerPath(), $value."\n");
    }
}
