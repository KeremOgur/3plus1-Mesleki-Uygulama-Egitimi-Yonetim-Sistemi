<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use \Laravel\Sanctum\HasApiTokens;
    public function allowedEnvironment(): bool
    {
        if (app()->environment('presentation')) {
            return config('app.url') === 'https://mueproject.onrender.com'
                && str_starts_with($this->external_subject ?? '', 'mue-demo:sim11:');
        }
        return !str_starts_with($this->external_subject??'','mue-demo:') || app()->environment('local','testing');
    }
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret','mfa_last_counter','mfa_confirmed_at',
    ];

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
            'active' => 'boolean',
            'mfa_secret'=>'encrypted','mfa_confirmed_at'=>'datetime','mfa_last_counter'=>'integer',
        ];
    }
}
