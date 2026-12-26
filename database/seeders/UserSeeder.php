<?php

namespace Database\Seeders;

use App\Models\User;
use App\UsernameBloomFilter;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(UsernameBloomFilter $filter): void
    {
        $filter->invalidate();
        User::query()->truncate();
        User::withoutEvents(fn () => User::factory(10000)->create());
        $this->command->call('users:build-bloom');
    }
}
