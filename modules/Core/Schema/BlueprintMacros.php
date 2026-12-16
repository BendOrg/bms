<?php

namespace Modules\Core\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;

/**
 * The columns every module's tables share, written one way (#176). Core's provider registers them, so
 * a migration writes:
 *
 *     $table->actor('created_by');              // who did it: a contact, null when BMS itself did it
 *     $table->actor('asked_by', nullable: false);
 *     $table->withdrawable();                   // withdrawn_at, withdrawn_by, withdrawal_reason
 *
 * A released migration runs again on every fresh database, so these macros are frozen like the
 * migrations that use them: never change what one makes. A new convention gets a new macro.
 */
final class BlueprintMacros
{
    public static function register(): void
    {
        /*
         * A contact who did something, with its foreign key. Contacts are never deleted, so the key
         * never stands in the way of a removal: a removed person keeps their row.
         */
        Blueprint::macro('actor', function (string $column, bool $nullable = true): ForeignKeyDefinition {
            /** @var Blueprint $this */
            $id = $this->foreignId($column);
            if ($nullable) {
                $id->nullable();
            }

            return $id->constrained('contacts');
        });

        /*
         * The three columns of a record that is withdrawn with a reason, never deleted (NeverDeleted).
         */
        Blueprint::macro('withdrawable', function (): void {
            /** @var Blueprint $this */
            $this->dateTime('withdrawn_at')->nullable();
            $this->actor('withdrawn_by');
            $this->string('withdrawal_reason', 255)->nullable();
        });
    }
}
