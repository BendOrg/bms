<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\Household;
use Modules\Register\Occupancy\WhoLivesWhere;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Today's residents of every current household as a CSV file, for whoever may view the contacts (view-contacts). */
class ResidentsCsvController extends Controller
{
    private const HEADER = ['lot_no', 'household', 'first_name', 'last_name', 'role', 'moved_in', 'email', 'phone', 'address'];

    public function __construct(private readonly WhoLivesWhere $where) {}

    public function __invoke(): StreamedResponse
    {
        $on = BendDate::now();
        $byHousehold = $this->where->residentsByHousehold($on);
        $households = Household::current()->with('lot')->whereIn('id', $byHousehold->keys())
            ->orderBy('lot_id')->orderBy('label')->orderBy('id')->get();

        $rows = [];
        foreach ($households as $household) {
            foreach ($byHousehold[$household->id]->sortBy(fn ($o) => [$o->contact->last_name, $o->contact->first_name]) as $occupancy) {
                $person = $occupancy->contact;
                $rows[] = [
                    $household->lot->lot_no, $household->label,
                    $person->first_name, $person->last_name, $occupancy->role,
                    $occupancy->moved_in->toDateString(), $person->email, $person->phone, $person->address,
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
