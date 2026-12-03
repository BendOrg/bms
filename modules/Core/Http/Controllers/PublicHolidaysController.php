<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\PublicHoliday;

class PublicHolidaysController extends Controller
{
    public function index()
    {
        $lines = PublicHoliday::query()->orderByDesc('holiday_date')->orderByDesc('id')->get();

        return view('core::holidays.index', ['lines' => $lines]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-holidays');

        $data = $request->validate([
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:80', fn ($a, $v, $fail) => trim((string) $v) === '' ? $fail('Give the holiday a name.') : null],
            'note' => ['nullable', 'string', 'max:160'],
        ], [
            'holiday_date.required' => 'Give the date as year-month-day.',
            'holiday_date.date_format' => 'Give the date as year-month-day.',
            'name.required' => 'Give the holiday a name.',
        ]);

        $note = trim((string) ($data['note'] ?? ''));
        $line = DB::transaction(function () use ($data, $note) {
            if (PublicHoliday::query()->current()->where('holiday_date', $data['holiday_date'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'holiday_date' => "A holiday on {$data['holiday_date']} already exists; withdraw it first.",
                ]);
            }

            $line = new PublicHoliday;
            $line->holiday_date = $data['holiday_date'];
            $line->name = trim($data['name']);
            $line->note = $note === '' ? null : $note;
            $line->save();

            return $line;
        }, 3);

        return redirect('/holidays')->with('status', "{$line->name} added on {$data['holiday_date']}.");
    }

    public function withdraw(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        Gate::authorize('manage-holidays');
        abort_if($holiday->withdrawn_at !== null, 422, 'This holiday is already withdrawn.');

        $data = $request->validate(['reason' => ['required', 'string', 'max:200', fn ($a, $v, $fail) => trim((string) $v) === '' ? $fail('Give a reason for withdrawing this holiday.') : null]],
            ['reason.required' => 'Give a reason for withdrawing this holiday.']);

        DB::transaction(function () use ($holiday, $data) {
            $fresh = PublicHoliday::query()->lockForUpdate()->findOrFail($holiday->id);
            abort_if($fresh->withdrawn_at !== null, 422, 'This holiday is already withdrawn.');
            $fresh->withdraw(trim($data['reason']));
        }, 3);

        return redirect('/holidays')->with('status', 'The holiday was withdrawn.');
    }
}
