<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ModuleSwitch;
use Modules\Core\Modules\ModuleRegistry;

class ModulesController extends Controller
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    public function index(): View
    {
        Gate::authorize('view-modules');

        $history = ModuleSwitch::query()->orderByDesc('id')->paginate(50);
        $people = Contact::query()->whereIn('id', $history->getCollection()->pluck('created_by')->filter()->unique())->get()->keyBy('id');
        $modules = $this->modules->switchable();

        return view('core::modules.index', [
            // Core, Groups and Register: always on, shown without a switch.
            'always' => array_diff_key($this->modules->all(), $modules),
            'modules' => $modules,
            'on' => array_map(fn (string $key) => $this->modules->isOn($key), array_combine(array_keys($modules), array_keys($modules))),
            'history' => $history,
            'people' => $people,
        ]);
    }

    public function switch(Request $request, string $key): RedirectResponse
    {
        Gate::authorize('switch-modules');
        $definition = $this->modules->switchable()[$key] ?? abort(404);

        $data = $request->validate([
            'state' => ['required', 'in:on,off'],
            'note' => ['required', 'string', 'max:200', fn ($a, $v, $fail) => trim((string) $v) === '' ? $fail('Say why the module is being switched.') : null],
        ], [
            'note.required' => 'Say why the module is being switched.',
            'note.max' => 'The note can be at most 200 characters.',
        ]);

        $on = $data['state'] === 'on';
        try {
            $this->modules->switchTo($key, $on, $data['note']);
        } catch (InvalidArgumentException $e) {
            // A module another one stands on, or one whose own requirement is off (ModuleDefinition::$requires).
            return redirect()->route('core.modules.index')->withInput()->withErrors(['note' => $e->getMessage()]);
        }

        return redirect()->route('core.modules.index')->with('status', "{$definition->name} switched ".($on ? 'on' : 'off').'.');
    }
}
