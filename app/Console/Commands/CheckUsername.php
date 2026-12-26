<?php

namespace App\Console\Commands;

use App\Models\User;
use App\UsernameBloomFilter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('users:check-username {username}')]
#[Description('Check username availability using the last Bloom snapshot and the database')]
class CheckUsername extends Command
{
    public function handle(UsernameBloomFilter $filter): int
    {
        $username = $this->argument('username');
        $match = $filter->mightContain($username);

        if ($match === false) {
            $this->info('Available in the Bloom snapshot. Database skipped.');

            return self::SUCCESS;
        }

        $this->line($match ? 'Bloom: possible match. Checking database.' : 'Bloom: inconclusive. Checking database.');
        $taken = User::where('username', $username)->exists();
        $this->info($taken ? 'Taken.' : 'Available.');

        return self::SUCCESS;
    }
}
