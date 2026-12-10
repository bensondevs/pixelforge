<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use PromptEdit\Finance\Actions\Wallet\GrantSignupCredits;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * The reviewer account has to be usable the moment it exists, and this seeder runs with
     * `WithoutModelEvents` - so nothing that hangs off user creation would fund it by accident. The grant
     * carries the user's id as its idempotency key, which makes it safe to ask for twice: an address that
     * registered first, and a database seeded a second time, still end up with one starter credit.
     */
    public function run(): void
    {
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        app(GrantSignupCredits::class)($user);
    }
}
