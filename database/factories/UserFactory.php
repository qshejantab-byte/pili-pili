<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public const PIN = '2580';

    protected static ?string $pinHash = null;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'pin_hash' => static::$pinHash ??= Hash::make(self::PIN),
            'is_owner' => false,
            'active' => true,
            'locale' => 'en',
        ];
    }

    public function owner(): static
    {
        return $this->state(fn () => ['is_owner' => true, 'role_id' => null]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['active' => false]);
    }
}
