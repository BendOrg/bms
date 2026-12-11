<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Register\Models\Occupancy;

/**
 * One resident of each household receives its bills, such as electricity, or work hours where the
 * policy has residents pay (#72). It mirrors the lot owner who receives the lot's invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->boolean('receives_bills')->default(false)->after('expected_until');
        });

        // Each household with someone living there as their home gets one ticked: the first to move in.
        // Saved through the model so each tick is audited.
        $first = Occupancy::current()->whereNull('moved_out')->orderBy('moved_in')->orderBy('id')->get()
            ->reject(fn (Occupancy $o) => $o->isStay())
            ->groupBy('household_id')
            ->map(fn ($occupancies) => $occupancies->first()->id);

        foreach ($first as $id) {
            $occupancy = Occupancy::findOrFail($id);
            $occupancy->receives_bills = true;
            $occupancy->save();
        }
    }

    public function down(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->dropColumn('receives_bills');
        });
    }
};
