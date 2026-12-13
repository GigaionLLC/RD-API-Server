<?php

namespace App\Services;

use App\Models\InstanceState;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The opaque string `/api/sysinfo_ver` returns, and the nonce that makes it change.
 *
 * The client caches the value it was given (`config::Status::get("sysinfo_ver")`) together with a
 * hash of its own sysinfo body, and skips re-uploading while the server keeps answering the same
 * string (`sync.rs:202-220`). That cache has to be invalidated when the *server's* copy of the
 * fleet may no longer be trustworthy — after a restart, or after a database was restored from a
 * backup — otherwise every device keeps skipping its upload and the restored rows stay stale.
 *
 * So the value is `<app version>-<instance nonce>`, and the nonce is rotated whenever the boot
 * marker on disk no longer matches the marker stored with the nonce:
 *
 *  - **Restart** — the container entrypoint writes a fresh marker on every start
 *    (`docker/entrypoint.sh`), which no row can match, so the first request after a restart
 *    rotates the nonce.
 *  - **Restored database** — the restored row carries the marker that was current when the backup
 *    was taken. It cannot match the marker on the current volume, so the nonce rotates again.
 *  - **No entrypoint** (source checkout, `php artisan serve`) — the marker is created on first use
 *    and the value stays stable. `php artisan rustdesk:instance:rotate` rotates it on demand.
 *
 * The client treats the value as an opaque string (equality only, never parsed), so the format is
 * ours to choose; it is kept short, printable and free of whitespace so it survives any header or
 * body handling on the way.
 */
class InstanceIdentity
{
    /** Path of the boot marker, relative to `storage_path()`. */
    public const BOOT_MARKER_FILE = 'app/.boot-marker';

    /** Marker used when the file cannot be written; stable, so it never rotates by accident. */
    public const UNKNOWN_MARKER = 'unavailable';

    /** Memoised for the lifetime of one request (the value cannot change mid-request). */
    private ?string $nonce = null;

    /**
     * The complete opaque string for `/api/sysinfo_ver`.
     */
    public function sysinfoVersion(): string
    {
        $version = trim((string) config('app.version'));

        return ($version === '' ? 'unknown' : $version).'-'.$this->nonce();
    }

    /**
     * This installation's current nonce, rotating it first if the boot marker says the process or
     * the database changed underneath us.
     */
    public function nonce(): string
    {
        if ($this->nonce !== null) {
            return $this->nonce;
        }

        $marker = $this->bootMarker();
        $state = InstanceState::query()->firstOrCreate(
            ['id' => 1],
            ['nonce' => $this->freshNonce(), 'boot_marker' => $marker, 'rotated_at' => now()],
        );

        if (! hash_equals((string) $state->boot_marker, $marker)) {
            $state = $this->rotate($marker);
        }

        return $this->nonce = (string) $state->nonce;
    }

    /**
     * Force a new nonce. Every client re-uploads its sysinfo on the next heartbeat after this,
     * which is what an operator wants after restoring a database by hand, importing devices, or
     * changing anything the fleet's cached copy does not know about.
     */
    public function forceRotation(): string
    {
        $this->nonce = null;

        return (string) $this->rotate($this->bootMarker())->nonce;
    }

    /**
     * Replace the nonce in a way that is safe under concurrent first requests: the write is
     * unconditional on the current value, so two requests racing to rotate end up with one of the
     * two new values — never with a half-updated row — and both values are valid from the client's
     * point of view (each simply asks for one more sysinfo upload).
     */
    private function rotate(string $marker): InstanceState
    {
        $nonce = $this->freshNonce();

        InstanceState::query()->updateOrCreate(
            ['id' => 1],
            ['nonce' => $nonce, 'boot_marker' => $marker, 'rotated_at' => now()],
        );

        /** @var InstanceState $state */
        $state = InstanceState::query()->findOrFail(1);

        return $state;
    }

    /**
     * The current boot marker: written by the container entrypoint on each start, created here on
     * first use for a source deployment.
     *
     * A marker that cannot be written falls back to a constant. Rotating on every request instead
     * would make every device re-upload its sysinfo every few seconds, which is far worse than a
     * value that only changes when somebody rotates it deliberately.
     */
    public function bootMarker(): string
    {
        $path = storage_path(self::BOOT_MARKER_FILE);

        try {
            if (File::isFile($path)) {
                $marker = trim((string) File::get($path));

                return $marker === '' ? self::UNKNOWN_MARKER : $marker;
            }

            $marker = $this->freshNonce();
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $marker."\n");

            return $marker;
        } catch (\Throwable) {
            return self::UNKNOWN_MARKER;
        }
    }

    private function freshNonce(): string
    {
        return Str::lower(Str::random(24));
    }
}
