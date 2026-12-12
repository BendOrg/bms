<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

class PolicySettingsController extends Controller
{
    public function __construct(private readonly SettingRegistry $registry, private readonly PolicySettings $settings, private readonly ModuleRegistry $modules) {}

    public function index()
    {
        Gate::authorize('view-settings');

        $lines = PolicySetting::query()->orderByDesc('effective_from')->orderByDesc('id')->get()->groupBy('setting_key');

        $groups = [];
        foreach ($this->registry->byModule() as $module => $definitions) {
            if (! $this->modules->isOn($module)) {
                continue;
            }
            foreach ($definitions as $definition) {
                try {
                    $now = $this->settings->get($definition->key);
                } catch (MissingPolicySetting) {
                    $now = null;
                }
                $groups[$module][] = ['definition' => $definition, 'lines' => $lines->get($definition->key, collect()), 'now' => $now];
            }
        }

        return view('core::settings.index', ['groups' => $groups]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-settings');

        $keys = array_keys($this->registry->all());
        $base = Validator::make($request->all(), ['setting_key' => ['required', 'string', Rule::in($keys)]], ['setting_key.in' => 'That setting does not exist.']);
        if ($base->fails()) {
            throw new ValidationException($base);
        }
        $definition = $this->registry->find($request->string('setting_key')->toString());
        abort_unless($this->modules->isOn($definition->module), 404);

        $data = $request->validate([
            'setting_key' => ['required'],
            'value' => $this->valueRules($definition),
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'decision_ref' => ['required', 'string', 'max:255', fn ($a, $v, $fail) => trim((string) $v) === '' ? $fail('Name the decision that set this.') : null],
        ], [
            'decision_ref.required' => 'Name the decision that set this.',
            'effective_from.date_format' => 'Give the start date as year-month-day.',
        ]);

        if ($definition->check !== null) {
            $problem = ($definition->check)($this->normalise($definition, (string) ($data['value'] ?? '')), $data['effective_from']);
            if ($problem !== null) {
                throw ValidationException::withMessages(['value' => $problem]);
            }
        }

        DB::transaction(function () use ($definition, $data, $request) {
            $clash = PolicySetting::query()->current()
                ->where('setting_key', $definition->key)
                ->whereDate('effective_from', $data['effective_from'])
                ->lockForUpdate()
                ->exists();
            if ($clash) {
                throw ValidationException::withMessages([
                    'effective_from' => "A line for {$definition->key} starting {$data['effective_from']} already exists; withdraw it first.",
                ]);
            }

            $line = new PolicySetting;
            $line->setting_key = $definition->key;
            $line->value = $this->normalise($definition, (string) ($data['value'] ?? ''));
            $line->effective_from = $data['effective_from'];
            $line->decision_ref = trim($data['decision_ref']);
            $line->created_by = $request->user()->id;
            $line->save();
        }, 3);

        return redirect("/settings#setting-{$definition->key}")->with('status', "{$definition->label}: new line added from {$data['effective_from']}.");
    }

    public function withdraw(Request $request, PolicySetting $setting)
    {
        Gate::authorize('manage-settings');
        // A stored line whose key is no longer defined has no module to be off; it can still be withdrawn.
        abort_if($this->registry->has($setting->setting_key) && ! $this->modules->isOn($this->registry->find($setting->setting_key)->module), 404);
        abort_if($setting->withdrawn_at !== null, 422, 'This line is already withdrawn.');

        $data = $request->validate(['reason' => ['required', 'string', 'max:200', fn ($a, $v, $fail) => trim((string) $v) === '' ? $fail('Give a reason for withdrawing this line.') : null]],
            ['reason.required' => 'Give a reason for withdrawing this line.']);

        DB::transaction(function () use ($setting, $data) {
            $fresh = PolicySetting::query()->lockForUpdate()->findOrFail($setting->id);
            abort_if($fresh->withdrawn_at !== null, 422, 'This line is already withdrawn.');
            $superseded = PolicySetting::query()->current()
                ->where('setting_key', $fresh->setting_key)
                ->whereDate('effective_from', '>', $fresh->effective_from)
                ->exists();
            abort_if($superseded, 422, 'A newer line supersedes this one. Withdraw the newer line first.');
            $fresh->withdraw(trim($data['reason']));
        }, 3);

        return redirect("/settings#setting-{$setting->setting_key}")->with('status', 'The line was withdrawn.');
    }

    /**
     * @return list<mixed>
     */
    private function valueRules(SettingDefinition $definition): array
    {
        $empty = ['nullable', 'string', 'max:255'];

        return match ($definition->kind) {
            'number' => [...$empty, 'numeric'],
            'money' => [...$empty, 'regex:/^\d+(\.\d{1,2})?$/'],
            'yesno' => ['required', Rule::in(['yes', 'no'])],
            'choice' => ['required', Rule::in($definition->choices)],
            'months' => [...$empty, function ($attribute, $value, $fail) {
                $seen = [];
                foreach (explode(',', (string) $value) as $part) {
                    $part = trim($part);
                    if (in_array((int) $part, $seen, true)) {
                        $fail('Each month may appear only once.');

                        return;
                    }
                    $seen[] = (int) $part;
                    if (! ctype_digit($part) || (int) $part < 1 || (int) $part > 12) {
                        $fail('Give months as numbers from 1 to 12, separated by commas.');

                        return;
                    }
                }
            }],
            default => $empty,
        };
    }

    private function normalise(SettingDefinition $definition, string $value): string
    {
        $value = trim($value);

        return $definition->kind === 'months' ? preg_replace('/\s+/', '', $value) : $value;
    }
}
