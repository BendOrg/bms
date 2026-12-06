<?php

namespace Modules\Core\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Database\Factories\ContactFactory;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\GroupMembership;

/**
 * A person known to Bend, with or without a log-in. The log-in is a property of the
 * contact: a contact with level None has no password and cannot sign in.
 */
#[Fillable(['first_name', 'last_name', 'email', 'password', 'birth_date', 'address', 'phone', 'mobile', 'notes'])]
#[Hidden(['password', 'remember_token'])]
class Contact extends Authenticatable
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory, Notifiable, RecordsAudit;

    protected $attributes = ['active' => true, 'access_level' => 'neighbour'];

    protected $table = 'contacts';

    protected string $auditModule = 'core';

    protected array $auditHidden = ['password', 'remember_token'];

    /** The audit trail records only that a birth date is set, never the date. */
    protected array $auditMasked = ['birth_date'];

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
    }

    protected static function booted(): void
    {
        // The person behind an organisation logs in as themselves.
        static::saving(function (self $contact) {
            if ($contact->isOrganisation() && $contact->access_level !== AccessLevel::None) {
                throw new InvalidArgumentException('An organisation contact cannot have a log-in.');
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'access_level' => AccessLevel::class,
            'active' => 'boolean',
            'birth_date' => 'date',
            'details_confirmed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * "First Last", or "Organisation (First Last)" for an organisation, whose names are
     * the person we write to. Read only. @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(function (mixed $value, array $attributes) {
            $person = trim(($attributes['first_name'] ?? '').' '.($attributes['last_name'] ?? ''));
            $organisation = trim((string) ($attributes['organisation_name'] ?? ''));

            return $organisation === '' ? $person : "{$organisation} ({$person})";
        });
    }

    /** An organisation, such as a trust that owns a lot. It never has a log-in. */
    public function isOrganisation(): bool
    {
        return trim((string) $this->organisation_name) !== '';
    }

    /** @return BelongsTo<Contact, $this> */
    public function carer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carer_contact_id');
    }

    /** @return HasMany<GroupMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class)->whereNull('group_memberships.withdrawn_at');
    }

    /**
     * Makes the current memberships match the ticked groups. A new tick adds a member;
     * an untick withdraws the membership with the reason "Left the group". A group the
     * contact stays in is left alone, so a convenor role survives.
     *
     * @param  list<int>  $groupIds
     */
    public function syncGroups(array $groupIds): void
    {
        DB::transaction(function () use ($groupIds) {
            $current = GroupMembership::query()->where('contact_id', $this->id)->current()->get();

            foreach ($current as $membership) {
                if (! in_array($membership->group_id, $groupIds, true)) {
                    $membership->withdraw('Left the group');
                }
            }

            $held = $current->pluck('group_id')->all();
            foreach (array_diff($groupIds, $held) as $groupId) {
                $membership = new GroupMembership;
                $membership->contact_id = $this->id;
                $membership->group_id = $groupId;
                $membership->save();
            }
        });
    }
}
