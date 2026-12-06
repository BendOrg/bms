<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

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
        return $this->state(fn (array $attributes) => [
            'access_level' => AccessLevel::None->value,
            'password' => null,
            'remember_token' => null,
        ]);
    }

    /** A child looked after by the given carer (a carer link from their birth), with no log-in. */
    public function child(Contact $carer): static
    {
        return $this->state(fn (array $attributes) => [
            'birth_date' => now()->subYears(8)->toDateString(),
            'access_level' => AccessLevel::None->value,
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
            'remember_token' => null,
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
}
