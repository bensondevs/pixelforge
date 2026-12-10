<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use PromptEdit\Finance\Actions\Wallet\GrantSignupCredits;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    public function __construct(private readonly GrantSignupCredits $grantSignupCredits) {}

    /**
     * Validate and create a newly registered user.
     *
     * The starter credit is granted here rather than by a model event because this is the one registration
     * path a person actually walks, and an account that leaves it with a zero balance cannot generate
     * anything until it finds the credits page. The grant is keyed to the user's id, so it is safe even if
     * the seeder or a retried request asks for the same cents again.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        ($this->grantSignupCredits)($user);

        return $user;
    }
}
