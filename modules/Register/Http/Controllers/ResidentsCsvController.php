<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Audit\AuditTrail;
use Modules\Register\Models\Household;
use Modules\Register\Register\WhoLivesWhere;

class ResidentsCsvController extends Controller
{
    private const HEADER = ['lot_no', 'street_no', 'household', 'first_name', 'last_name', 'role', 'moved_in', 'email', 'phone', 'postal_address'];

    public function __construct(private readonly WhoLivesWhere $where) {}

    public function __invoke()
    {
        Gate::authorize('view-contacts');

        $on = now()->timezone('Australia/Sydney');
        $byHousehold = $this->where->residentsByHousehold($on);
        $households = Household::current()->with('lot')->whereIn('id', $byHousehold->keys())
            ->orderBy('lot_id')->orderBy('label')->orderBy('id')->get();

        $rows = [];
        foreach ($households as $household) {
            foreach ($byHousehold[$household->id]->sortBy(fn ($o) => [$o->person->last_name, $o->person->first_name]) as $occupancy) {
                $person = $occupancy->person;
                $rows[] = [
                    $household->lot->lot_no, $household->lot->street_no, $household->label,
                    $person->first_name, $person->last_name, $occupancy->role,
                    $occupancy->moved_in->toDateString(), $person->email, $person->phone, $person->postal_address,
                ];
            }
        }

        AuditTrail::record('register', 'export', 'Residents downloaded (CSV), '.count($rows).' rows');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // A byte-order mark, so a spreadsheet reads the names as UTF-8.
            fwrite($out, "\u{FEFF}");
            fputcsv($out, self::HEADER, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(self::safe(...), $row), ',', '"', '');
            }
            fclose($out);
        }, 'residents-'.$on->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A cell a spreadsheet would read as a formula (or a tab or return in front of one) is prefixed with a single quote. */
    private static function safe(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
}
