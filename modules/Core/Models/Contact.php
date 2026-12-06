<?php

namespace Modules\Core\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Database\Factories\ContactFactory;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\Person;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class Contact extends Authenticatable
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory, Notifiable, RecordsAudit;

    protected $attributes = ['active' => true, 'access_level' => 'neighbour'];

    protected $table = 'contacts';

    protected string $auditModule = 'core';

    protected array $auditHidden = ['password', 'remember_token'];

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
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
        ];
    }

    /** @return HasOne<Person, $this> */
    public function person(): HasOne
    {
        return $this->hasOne(Person::class, 'user_id');
    }
}
