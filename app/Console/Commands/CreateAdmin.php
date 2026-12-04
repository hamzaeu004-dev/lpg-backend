<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Create (or reset) the admin login from the terminal. No seeder, no signup page needed.
 *
 *   php artisan app:create-admin
 *   php artisan app:create-admin --name="Owner" --email=owner@example.com --password=secret123
 *
 * Running it again with the same email changes that user's name and password.
 * The user becomes the Owner (super admin): every permission check is skipped for them.
 */
class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {--name=} {--email=} {--password=}';

    protected $description = 'Create or reset the admin user who can log in to the ERP';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Name');
        $email = $this->option('email') ?: $this->ask('Email');
        $password = $this->option('password') ?: $this->secret('Password (min 8 characters)');

        $validator = Validator::make(
            compact('name', 'email', 'password'),
            [
                'name' => 'required|string|max:255',
                'email' => 'required|email|max:255',
                'password' => 'required|string|min:8',
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $ownerRole = Role::where('slug', Role::OWNER)->first();

        if (! $ownerRole) {
            $this->error('Owner role not found. Run first: php artisan db:seed --class=RbacSeeder');

            return self::FAILURE;
        }

        // The "hashed" cast on the User model hashes the password automatically
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password, 'role_id' => $ownerRole->id, 'status' => true]
        );

        // is_super_admin is not fillable, so it is set directly here (the only place it is set)
        $user->forceFill(['is_super_admin' => true])->save();

        $this->info(($user->wasRecentlyCreated ? 'Admin created: ' : 'Admin updated: ').$user->email);

        return self::SUCCESS;
    }
}
