<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\IpBlock;

/** Whoever has manage-ip-blocks sees the blocked addresses and can lift a block early (#78). */
class IpBlockController extends Controller
{
    public function index(): View
    {
        Gate::authorize('manage-ip-blocks');

        return view('core::ip-blocks.index', [
            'blocks' => IpBlock::query()->inForce()->orderBy('blocked_until')->get(),
            'recent' => IpBlock::query()->where('created_at', '>=', now()->subDays(30))
                ->where(fn ($q) => $q->whereNotNull('withdrawn_at')->orWhere('blocked_until', '<=', now()))
                ->orderByDesc('created_at')->get(),
        ]);
    }

    public function lift(Request $request, int $block): RedirectResponse
    {
        Gate::authorize('manage-ip-blocks');
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']],
            ['reason.required' => 'Give a reason for lifting the block.']);
        $reason = trim($data['reason']);

        $lifted = DB::transaction(function () use ($block, $reason) {
            $fresh = IpBlock::query()->inForce()->lockForUpdate()->findOrFail($block);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect('/ip-blocks')->with('status', 'The block on '.($lifted->ip_address ?? 'a removed address').' is lifted.');
    }
}
