<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The address at which a person last proved they read its mail: they set a password from a link mailed
 * there, or confirmed a move of their log-in to it (#319). A log-in is given back only at this address,
 * so a system admin cannot end someone's log-in, change the email and give the log-in back to an address
 * the admin reads. Null until the person first does either; existing rows start empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('confirmed_email')->nullable()->after('password_set_at');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('confirmed_email');
        });
    }
};
