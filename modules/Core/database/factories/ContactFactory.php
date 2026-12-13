<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Tests\Support\AbilityFixture;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    protected $model = Contact::class;

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /** Temporary (until the log-in flag replaces access_level): starter group key => the level it stands in for. */
    private const LEVEL_OF_GROUP = [
        'finance-team' => 'treasurer',
        'admin-team' => 'secretary',
        'bookkeepers' => 'bookkeeper',
        'convenors' => 'convenor',
        'residents' => 'neighbour',
        'house-sitters' => 'house_sitter',
        'auditors' => 'auditor',
    ];

    /** @var list<string> the starter groups the made contact joins */
    private array $groupKeys = [];

    /** The default state joins Residents; the no-log-in states and inGroup() switch that off. */
    private bool $joinsResidents = true;

    protected function newInstance(array $arguments = [])
    {
        $new = parent::newInstance($arguments);
        $new->groupKeys = $this->groupKeys;
        $new->joinsResidents = $this->joinsResidents;

        return $new;
    }

    protected function callAfterCreating(Collection $instances, ?Model $parent = null)
    {
        parent::callAfterCreating($instances, $parent);

        $keys = $this->groupKeys;
        if ($this->joinsResidents && $keys === []) {
            $keys = ['residents'];
        }
        if ($keys === []) {
            return;
        }

        AbilityFixture::registerMissing();
        $instances->each(function (Contact $contact) use ($keys) {
            foreach (array_unique($keys) as $key) {
                StarterGroups::ensure($key)->addMember($contact, null);
            }
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'access_level' => AccessLevel::Neighbour->value,
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            // Confirmed, so a test only meets the first-log-in welcome when it asks for it.
            'details_confirmed_at' => now(),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /** A contact with no log-in: level None and no password. The email stays. */
    public function withoutLogin(): static
    {
        $factory = $this->state(fn (array $attributes) => [
            'access_level' => AccessLevel::None->value,
            'password' => null,
            'remember_token' => null,
        ]);
        $factory->joinsResidents = false;

        return $factory;
    }

    /** A child looked after by the given carer (a carer link from their birth), with no log-in. */
    public function child(Contact $carer): static
    {
        return $this->withoutLogin()->state(fn (array $attributes) => [
            'birth_date' => now()->subYears(8)->toDateString(),
            'email' => null,
            'email_verified_at' => null,
        ])->caredForBy($carer);
    }

    /** Looked after by the given carer: a current carer link from the birth date, or from 2000 without one. */
    public function caredForBy(Contact $carer): static
    {
        return $this->afterCreating(function (Contact $contact) use ($carer) {
            CarerLink::factory()->create([
                'contact_id' => $contact->id,
                'carer_contact_id' => $carer->id,
                'from' => $contact->birth_date?->toDateString() ?? '2000-01-01',
            ]);
        });
    }

    /** An organisation, written to through the factory's person, with no log-in. */
    public function organisation(string $name = 'Made-up Trust'): static
    {
        return $this->withoutLogin()->state(fn (array $attributes) => [
            'organisation_name' => $name,
            'birth_date' => null,
        ]);
    }

    public function level(AccessLevel $level): static
    {
        return $this->state(fn (array $attributes) => [
            'access_level' => $level->value,
        ]);
    }

    /** Joins the given starter groups (and only those, not Residents as well). */
    public function inGroup(string ...$keys): static
    {
        $factory = $this->state(fn (array $attributes) => [
            'access_level' => self::LEVEL_OF_GROUP[$keys[0]] ?? throw new \InvalidArgumentException("'{$keys[0]}' is not a starter group."),
        ]);
        $factory->groupKeys = [...$this->groupKeys, ...$keys];

        return $factory;
    }

    /** A contact who joins no group at all, not even Residents. */
    public function inNoGroup(): static
    {
        $factory = $this->newInstance();
        $factory->joinsResidents = false;

        return $factory;
    }

    /** A leaving user: a former resident, in no group. */
    public function leavingUser(): static
    {
        $factory = $this->state(fn (array $attributes) => [
            'access_level' => AccessLevel::FormerResident->value,
        ]);
        $factory->joinsResidents = false;

        return $factory;
    }
}
