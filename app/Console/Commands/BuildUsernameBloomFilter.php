<?php

namespace App\Console\Commands;

use App\Models\User;
use App\UsernameBloomFilter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

#[Signature('users:build-bloom')]
#[Description('Rebuild and verify the username Bloom filter from the users table')]
class BuildUsernameBloomFilter extends Command
{
    public function handle(UsernameBloomFilter $filter): int
    {
        return $filter->rebuild($this->build(...));
    }

    private function build(): int
    {
        $redis = Redis::connection('bloom');
        $temporaryKey = UsernameBloomFilter::KEY.':building:'.Str::uuid();
        $capacity = max(1, User::query()->count());

        if (! $redis->rawCommand('BF.RESERVE', $temporaryKey, 0.01, $capacity)) {
            $this->error('Could not reserve the Bloom filter.');

            return self::FAILURE;
        }

        $verified = 0;
        $batches = 0;

        try {
            $users = User::query()->select('id', 'username')->lazyById(500);

            foreach ($users->chunk(500) as $batch) {
                $usernames = $batch->pluck('username')->map(UsernameBloomFilter::normalize(...))->values()->all();
                $added = $redis->rawCommand('BF.MADD', $temporaryKey, ...$usernames);

                if (! is_array($added) || count($added) !== count($usernames)) {
                    $this->error('Failed to insert a batch.');

                    return self::FAILURE;
                }

                $matches = $redis->rawCommand('BF.MEXISTS', $temporaryKey, ...$usernames);

                if ($matches !== array_fill(0, count($usernames), 1)) {
                    $this->error('Membership verification failed.');

                    return self::FAILURE;
                }

                $verified += count($usernames);
                $batches++;
            }

            if (! $redis->rename($temporaryKey, UsernameBloomFilter::KEY)) {
                $this->error('Could not publish the Bloom filter.');

                return self::FAILURE;
            }
        } finally {
            $redis->del($temporaryKey);
        }

        $this->info("Verified usernames: {$verified}. Batches: {$batches}.");

        return self::SUCCESS;
    }
}
