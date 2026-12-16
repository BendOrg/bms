<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A stay the person recorded for themselves on My details (#180). Nobody at the household has
        // vouched for it, so it opens no lot page.
        Schema::table('occupancies', function (Blueprint $table) {
            $table->boolean('self_declared')->default(false)->after('receives_bills');
        });
    }

    public function down(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->dropColumn('self_declared');
        });
    }
};
