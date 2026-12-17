<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\IpBlock;
use Modules\Core\Security\SecurityConfig;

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
            'blockHours' => SecurityConfig::int('ip_block_hours'),
            'blockFailures' => SecurityConfig::int('ip_block_failures'),
            'blockWindowMinutes' => SecurityConfig::int('ip_block_window_minutes'),
        ]);
    }

    public function lift(Request $request, int $block): RedirectResponse
    {
        Gate::authorize('manage-ip-blocks');
        $reason = $this->validReason($request, 'Give a reason for lifting the block.');

        $lifted = DB::transaction(function () use ($block, $reason) {
            $fresh = IpBlock::query()->inForce()->lockForUpdate()->findOrFail($block);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect()->route('core.ip-blocks.index')->with('status', "The block on {$lifted->ip_address} is lifted.");
    }
}
