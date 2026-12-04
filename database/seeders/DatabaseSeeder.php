<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     * The owner login is created with: php artisan app:create-admin
     */
    public function run(): void
    {
        $this->call(RbacSeeder::class);
    }
}
