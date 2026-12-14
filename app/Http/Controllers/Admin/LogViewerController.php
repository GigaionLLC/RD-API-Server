<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ServerLogReader;
use App\Support\LogSecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The application log, read-only, in the console (System → Server logs).
 *
 * Gated behind `settings.view`: the log names devices, addresses and failures, which is the
 * same class of information the settings screens and the support report already show to that
 * permission. Everything is redacted through {@see LogSecretRedactor} on the way
 * out, including the download — the redaction is not a rendering choice.
 *
 * The file is chosen by name only and resolved through ServerLogReader, which refuses anything
 * outside `storage/logs`. A bad `file` parameter is a 404, not an error message: explaining
 * *why* a path was rejected is how a path probe learns which directories exist.
 */
class LogViewerController extends Controller
{
    public function __construct(private readonly ServerLogReader $reader) {}

    public function index(Request $request): View
    {
        $state = $this->state($request);

        return view('admin.logs.index', [
            'files' => $this->reader->files(),
            'current' => $state['path'] === null ? null : basename($state['path']),
            'entries' => $state['path'] === null ? [] : $this->reader->entries($state['path'], $state['lines'], $state['level']),
            'lines' => $state['lines'],
            'level' => $state['level'],
            'lineChoices' => ServerLogReader::LINE_CHOICES,
            'levels' => ServerLogReader::LEVELS,
            'directory' => $this->reader->directory(),
        ]);
    }

    public function download(Request $request): Response
    {
        $state = $this->state($request);

        if ($state['path'] === null) {
            abort(404);
        }

        // The resolved name is already a validated `*.log` basename; the sanitiser is for the
        // header, where a quote in a filename would break out of the disposition.
        $name = (string) preg_replace(
            '/[^A-Za-z0-9._-]/',
            '-',
            'rd-api-server-'.basename($state['path']).'-'.now()->format('Ymd-His').'.log',
        );

        return response($this->reader->export($state['path'], $state['lines'], $state['level']))
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="'.$name.'"')
            // A log is deployment data: never let a shared cache or a proxy keep a copy.
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Validated view state: which file, how many lines, which level.
     *
     * `level` and `lines` fall back to their defaults rather than erroring — the selects are
     * finite, so a stray value means a hand-edited URL, and showing the log with defaults is a
     * better answer than a validation page. `file` is different: an unusable name is a 404.
     *
     * @return array{path: string|null, lines: int, level: string|null}
     */
    private function state(Request $request): array
    {
        $lines = (int) $request->query('lines', 200);
        if (! in_array($lines, ServerLogReader::LINE_CHOICES, true)) {
            $lines = 200;
        }

        $level = strtolower((string) $request->query('level', ''));
        if (! in_array($level, ServerLogReader::LEVELS, true)) {
            $level = null;
        }

        $requested = $request->query('file');
        $path = $this->reader->resolve(is_string($requested) ? $requested : null);

        if ($path === false) {
            abort(404);
        }

        return ['path' => $path, 'lines' => $lines, 'level' => $level];
    }
}
