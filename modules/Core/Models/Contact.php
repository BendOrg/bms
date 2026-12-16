<?php

namespace Modules\Core\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Database\Factories\ContactFactory;
use Modules\Core\Logins\EndSessions;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\GroupMembership;

/**
 * A person known to Bend, with or without a log-in. The log-in is a property of the
 * contact: a contact whose log-in kind is None cannot sign in.
 */
#[Fillable(['first_name', 'last_name', 'email', 'password', 'address', 'address_for_service', 'phone', 'mobile', 'notes'])]
#[Hidden(['password', 'remember_token'])]
class Contact extends Authenticatable
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory, Notifiable, RecordsAudit {
        RecordsAudit::withdraw as private withdrawRecord;
    }

    /** As the database: a new contact has no log-in until a system admin gives it one. */
    protected $attributes = ['active' => true, 'login' => 'none'];

    protected $table = 'contacts';

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['login'];

    protected array $auditHidden = ['password', 'remember_token'];

    /** Kept beside the audit trail, so they can be wiped when the person is removed. */
    protected array $auditPersonal = ['first_name', 'last_name', 'organisation_name', 'email', 'login_email', 'address', 'address_for_service', 'phone', 'mobile', 'notes', 'withdrawal_reason'];

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
    }

    protected static function booted(): void
    {
        // The person behind an organisation logs in as themselves.
        static::saving(function (self $contact) {
            if ($contact->isOrganisation() && $contact->login !== LoginKind::None) {
                throw new InvalidArgumentException('An organisation contact cannot have a log-in.');
            }
        });
        // A new password, log-in kind, switch or email ends the sessions opened before it (#154).
        static::updated(function (self $contact) {
            if (array_intersect(EndSessions::COLUMNS, array_keys($contact->getChanges())) !== []) {
                EndSessions::forChangeTo($contact);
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
            'login' => LoginKind::class,
            'active' => 'boolean',
            'details_confirmed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'left_on' => 'date',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * "First Last", or "Organisation (First Last)" for an organisation, whose names are
     * the person we write to; an organisation without such a person is its name alone.
     * Read only. @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(function (mixed $value, array $attributes) {
            if (($attributes['removed_at'] ?? null) !== null) {
                return $this->removedName();
            }
            $person = trim(($attributes['first_name'] ?? '').' '.($attributes['last_name'] ?? ''));
            $organisation = trim((string) ($attributes['organisation_name'] ?? ''));

            if ($organisation === '') {
                return $person;
            }

            return $person === '' ? $organisation : "{$organisation} ({$person})";
        });
    }

    /**
     * The name as lists show it, so they read in alphabetical order: "Last, First" for a person, and
     * the organisation's own name, with the person we write to, for an organisation.
     */
    protected function listName(): Attribute
    {
        return Attribute::get(function (mixed $value, array $attributes) {
            if (($attributes['removed_at'] ?? null) !== null) {
                return $this->removedName();
            }
            $first = trim((string) ($attributes['first_name'] ?? ''));
            $last = trim((string) ($attributes['last_name'] ?? ''));
            $organisation = trim((string) ($attributes['organisation_name'] ?? ''));
            if ($organisation !== '') {
                return $this->name;
            }

            return $first === '' ? $last : ($last === '' ? $first : "{$last}, {$first}");
        });
    }

    /** Where formal notices go: the address for service, else the postal address, else nothing. */
    public function serviceAddress(): ?string
    {
        $own = trim((string) $this->address_for_service);
        if ($own !== '') {
            return $own;
        }
        $postal = trim((string) $this->address);

        return $postal !== '' ? $postal : null;
    }

    /** An agency as the lot page shows it: "Bellingen Realty (Jo Smith), 2 Hyde St", leaving out what is blank. */
    public function agencyLine(): string
    {
        return implode(', ', array_filter([$this->name, $this->serviceAddress() ?? ''], fn (string $part) => $part !== ''));
    }

    /** Whether the person gave an address for service of their own, apart from the postal address. */
    public function hasOwnServiceAddress(): bool
    {
        return trim((string) $this->address_for_service) !== '';
    }

    /** Whether the person's data was removed on their request: the record stays, de-identified. */
    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /** What every list and history shows in place of a removed person's name. */
    private function removedName(): string
    {
        return 'Removed person '.$this->getKey();
    }

    /**
     * Only contacts that are neither withdrawn nor removed: what pickers, searches and the contacts list
     * offer. History reaches a removed contact through its own links and shows "Removed person 123".
     *
     * @param  Builder<static>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('withdrawn_at'))->whereNull($this->qualifyColumn('removed_at'));
    }

    /**
     * Current contacts that may be offered for a new link, hours entry or sheet: not someone whose removal
     * is confirmed and only waiting for the roll period or the bills (#76). They stay visible in records.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOfferable(Builder $query): void
    {
        $query->current()->whereNotIn($this->qualifyColumn('id'), self::waitingRemovalIds());
    }

    /**
     * The contacts whose removal is confirmed but waiting.
     *
     * @return list<int>
     */
    public static function waitingRemovalIds(): array
    {
        return RemovalRequest::query()->where('status', RemovalRequest::WAITING)->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    /** What a page says when it refuses to change someone whose removal is confirmed and waiting. */
    public const REMOVAL_WAITING = 'This person\'s data is being removed, so nothing more can be added to their record.';

    /** Whether the contact's removal is confirmed and waiting for the bills or the roll keeping period (#76). */
    public function isRemovalWaiting(): bool
    {
        return RemovalRequest::query()->where('contact_id', $this->id)->where('status', RemovalRequest::WAITING)->exists();
    }

    /** Whether the contact has a log-in: any kind but None. A switched-off log-in is still a log-in. */
    public function hasLogin(): bool
    {
        return $this->login !== LoginKind::None;
    }

    /** A system admin passes every ability check, but never an object rule or a switched-off module. */
    public function isSystemAdmin(): bool
    {
        return $this->login === LoginKind::SystemAdmin;
    }

    /** A log-in kept for someone who left Bend: their own details and hours only. */
    public function isLeavingUser(): bool
    {
        return $this->login === LoginKind::LeavingUser;
    }

    /** The contact's own text in the audit trail is theirs. */
    public function auditPersonOwner(): ?int
    {
        return $this->id;
    }

    /** A token for audit summaries: the trail shows the contact's name at the time, until they are removed. */
    public function auditRef(): string
    {
        return '{contact:'.$this->id.'}';
    }

    /**
     * Withdraws the contact. One that has a log-in loses it first (kind None), so a withdrawn contact
     * never holds a log-in and its email no longer counts against another log-in's. Every access-group
     * membership is withdrawn in the same step. The last system admin is never withdrawn (LastSystemAdmin).
     */
    public function withdraw(string $reason): void
    {
        DB::transaction(function () use ($reason) {
            if ($this->isSystemAdmin()) {
                LastSystemAdmin::guard($this);
            }
            if ($this->hasLogin()) {
                $old = $this->login;
                $this->login = LoginKind::None;
                $this->save();
                AuditTrail::record('core', 'login_change', "{$this->auditRef()}'s log-in ({$old->label()}) was removed because the contact is withdrawn.", $this,
                    ['login' => $old->value], ['login' => LoginKind::None->value]);
            }
            $by = Auth::user();
            $this->leaveAccessGroups('The contact is withdrawn', $by instanceof self ? $by : null);
            $this->withdrawRecord($reason);
        });
    }

    /**
     * Withdraws every current access-group membership ($by null: BMS did it), and forgets the
     * abilities worked out for this contact, so the next check already says no.
     */
    public function leaveAccessGroups(string $reason, ?self $by = null): void
    {
        DB::transaction(function () use ($reason, $by) {
            $rows = AccessGroupMember::query()->current()->where('contact_id', $this->id)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->withdrawBy($by, $reason);
            }
        });
        app(Access::class)->forget($this);
    }

    /**
     * The current access groups the contact is a current member of, by name.
     *
     * @return BelongsToMany<AccessGroup, $this>
     */
    public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class, 'access_group_members')
            ->wherePivotNull('withdrawn_at')
            ->whereNull('access_groups.withdrawn_at')
            ->orderBy('access_groups.name');
    }

    /** An organisation, such as a trust that owns a lot. It never has a log-in. */
    public function isOrganisation(): bool
    {
        return trim((string) $this->organisation_name) !== '';
    }

    /**
     * Only people: an organisation never lives on a lot, works or owes hours.
     *
     * @param  Builder<static>  $query
     */
    public function scopePeople(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('organisation_name'))->orWhere($this->qualifyColumn('organisation_name'), ''));
    }

    /**
     * The carers and parents who look after this contact on the day (today when none is given):
     * a current link, and a carer who is not withdrawn.
     *
     * @return Collection<int, Contact>
     */
    public function carers(?CarbonImmutable $on = null): Collection
    {
        return self::current()
            ->whereIn('id', CarerLink::query()->inForce($on)->where('contact_id', $this->id)->select('carer_contact_id'))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get();
    }

    /**
     * The people this contact looks after on the day (today when none is given).
     *
     * @return Collection<int, Contact>
     */
    public function caredFor(?CarbonImmutable $on = null): Collection
    {
        return self::current()
            ->whereIn('id', CarerLink::query()->inForce($on)->where('carer_contact_id', $this->id)->select('contact_id'))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get();
    }

    /** Whether this contact looks after the other on the day: a current link, neither of them withdrawn. */
    public function isCarerOf(Contact $other, ?CarbonImmutable $on = null): bool
    {
        return $this->withdrawn_at === null && $other->withdrawn_at === null && $this->id !== $other->id
            && CarerLink::query()->inForce($on)->where('carer_contact_id', $this->id)->where('contact_id', $other->id)->exists();
    }

    /**
     * Who gets the general notices meant for this contact: the contact itself when it has an email,
     * otherwise each current carer with an email (each gets a copy), otherwise nobody. A withdrawn
     * contact gets nothing. The kind of log-in plays no part. Log-in mails (invitations, password links,
     * the email-change notice) never come through here: they go to the log-in's own address.
     *
     * @return Collection<int, Contact>
     */
    public function mailTo(): Collection
    {
        if ($this->withdrawn_at !== null) {
            return new Collection;
        }
        if (trim((string) $this->email) !== '') {
            return new Collection([$this]);
        }

        return $this->carers()->filter(fn (Contact $carer) => trim((string) $carer->email) !== '')->values();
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
