<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Register\Models\LotOwner;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->boolean('receives_invoice')->default(false)->after('owned_to');
        });

        // Each lot with current owners gets one ticked: the first entered. Saved through the model so each tick is audited.
        $firstIds = LotOwner::current()->whereNull('owned_to')->orderBy('id')->get()
            ->groupBy('lot_id')
            ->map(fn ($owners) => $owners->first()->id);

        foreach ($firstIds as $id) {
            $owner = LotOwner::findOrFail($id);
            $owner->receives_invoice = true;
            $owner->save();
        }
    }

    public function down(): void
    {
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->dropColumn('receives_invoice');
        });
    }
};
