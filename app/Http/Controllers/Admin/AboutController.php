<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemInfo;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * About this server: versions, build shape and migration state (System group).
 *
 * Read-only by design. It answers "what am I running, and is it fully upgraded?" — the two
 * questions asked at the start of every support thread — without exposing a secret or running
 * a command.
 */
class AboutController extends Controller
{
    public function __construct(private readonly SystemInfo $info) {}

    public function index(Request $request): View
    {
        $application = $this->info->application();
        $build = $this->info->build();
        $schema = $this->info->schema();
        $commit = $this->info->commit();

        return view('admin.about', compact('application', 'build', 'schema', 'commit'));
    }
}
