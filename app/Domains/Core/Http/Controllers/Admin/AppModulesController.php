<?php

namespace App\Domains\Core\Http\Controllers\Admin;

use App\Domains\Core\Support\Modules;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Modules switched on for the whole application — global admins only.
 * A module switched off here is gone for everyone, whatever the center
 * or account settings say; those settings are kept for when it comes back.
 */
class AppModulesController extends Controller
{
    public function edit(Request $request): Response
    {
        abort_unless($request->user()->isGlobalAdmin(), 403);

        return Inertia::render('Admin/Modules/Index', [
            'allModules' => Modules::all(),
            'enabled' => Modules::globallyEnabled(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isGlobalAdmin(), 403);

        $validated = $request->validate([
            'enabled' => ['present', 'array'],
            'enabled.*' => [Rule::in(Modules::all())],
        ]);

        Modules::setGloballyEnabled($validated['enabled']);

        return back()->with('success', __('centers.modules_saved'));
    }
}
