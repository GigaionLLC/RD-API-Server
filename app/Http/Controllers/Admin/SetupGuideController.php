<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SetupGuide;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The setup guide: one page that walks a new administrator through configuring the server,
 * in the order the product actually needs the pieces, and links to the page where each step
 * is done. It never duplicates those pages' forms — it reads state and links.
 */
class SetupGuideController extends Controller
{
    public function __construct(private readonly SetupGuide $guide) {}

    public function index(Request $request): View
    {
        $steps = $this->guide->steps($request->user());

        return view('admin.setup.index', [
            'steps' => $steps,
            'progress' => $this->guide->progress($steps),
        ]);
    }
}
