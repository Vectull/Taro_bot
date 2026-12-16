<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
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
        'telegram_id',
        'telegram_username',
        'sex',
        'age',
        'height_cm',
        'weight_kg',
        'activity_level',
        'goal',
        'profile_setup_step',
        'target_calories',
        'target_protein',
        'target_fat',
        'target_carbs',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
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
            'telegram_id' => 'integer',
            'age' => 'integer',
            'height_cm' => 'float',
            'weight_kg' => 'float',
            'target_calories' => 'float',
            'target_protein' => 'float',
            'target_fat' => 'float',
            'target_carbs' => 'float',
        ];
    }

    public function mealEntries()
    {
        return $this->hasMany(MealEntry::class);
    }
}
