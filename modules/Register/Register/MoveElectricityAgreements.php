<?php

namespace Modules\Register\Register;

use Illuminate\Support\Facades\DB;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\PolicySignature;

/**
 * Turns the electricity agreement records into signatures of the Electricity Agreement policy.
 *
 * One accepted version per distinct version text among the not withdrawn rows, numbered by the earliest
 * signing date and in effect from it, without a file; one signature per row that has a signer. Rows with
 * no signer are skipped, and a version no signature points at is not created. The rows stay, for the
 * "info pack given on" date.
 */
class MoveElectricityAgreements
{
    public function __invoke(): void
    {
        $all = ElectricityAgreement::current()->whereNotNull('version')->orderBy('signed_on')->orderBy('id')->get();
        // A row with no signer cannot become a signature, and a version nobody signed must not be put in
        // force, since that would void every older signature. Such rows are skipped and counted.
        $rows = $all->whereNotNull('contact_id')->values();
        $skipped = $all->count() - $rows->count();
        if ($skipped > 0 && app()->runningInConsole()) {
            echo "  Skipped {$skipped} electricity agreement row(s) with no signer.\n";
        }

        DB::transaction(function () use ($rows) {
            if ($rows->isEmpty()) {
                return;
            }
            $policy = PolicySignatures::electricityAgreement();

            $number = (int) $policy->versions()->max('number');
            $versions = [];
            foreach ($rows->groupBy('version') as $text => $group) {
                $versions[(string) $text] = $group->first()->signed_on->toDateString();
            }
            asort($versions);

            $ids = [];
            foreach ($versions as $text => $date) {
                $version = PolicySignatures::takenOverVersion($policy, ++$number, $date, 'Taken over from the old agreements, version '.$text);
                $ids[$text] = $version->id;
            }

            foreach ($rows as $row) {
                $signature = new PolicySignature;
                $signature->policy_version_id = $ids[(string) $row->version];
                $signature->contact_id = $row->contact_id;
                $signature->household_id = $row->household_id;
                $signature->signed_on = $row->signed_on->toDateString();
                $signature->save();
            }
        });
    }
}
