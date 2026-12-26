<?php

namespace App;

use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use RedisException;
use Throwable;

class UsernameBloomFilter
{
    public const KEY = 'users:usernames:v2';

    private const UNICODE_MARKER = ':contains-unicode:';

    private const READY = self::KEY.':ready';

    private const BUILDING = self::KEY.':building';

    private function state(): Repository
    {
        return Cache::store(app()->runningUnitTests() ? 'array' : 'file');
    }

    public function invalidate(): void
    {
        $this->state()->forget(self::BUILDING);
        $this->state()->forget(self::READY);
    }

    public function rebuild(callable $build): int
    {
        return $this->state()->lock(self::KEY.':sync', 300)->block(10, function () use ($build): int {
            $this->invalidate();
            $this->state()->put(self::BUILDING, true, 300);
            $result = $build();

            if ($result === 0 && $this->state()->has(self::BUILDING)) {
                $this->state()->forever(self::READY, true);
            }

            $this->state()->forget(self::BUILDING);

            return $result;
        });
    }

    public function add(string $username): void
    {
        try {
            $this->state()->lock(self::KEY.':sync', 300)->block(10, function () use ($username): void {
                if (! $this->state()->has(self::READY)) {
                    return;
                }

                $result = Redis::connection('bloom')->rawCommand(
                    'BF.INSERT', self::KEY, 'NOCREATE', 'ITEMS', self::normalize($username)
                );

                if ($result !== [1] && $result !== [0]) {
                    $this->invalidate();
                }
            });
        } catch (Throwable $exception) {
            $this->invalidate();
            report($exception);
        }
    }

    public static function normalize(string $username): string
    {
        // MySQL's unicode_ci can equate accented names with ASCII names.
        if (! mb_check_encoding($username, 'ASCII')) {
            return self::UNICODE_MARKER;
        }

        return strtolower(rtrim($username, ' '));
    }

    public function mightContain(string $username): ?bool
    {
        $normalized = self::normalize($username);

        if ($normalized === self::UNICODE_MARKER || ! extension_loaded('redis') || ! $this->state()->has(self::READY)) {
            return null;
        }

        try {
            $redis = Redis::connection('bloom');
            $matches = $redis->rawCommand('BF.MEXISTS', self::KEY, $normalized, self::UNICODE_MARKER);

            if ($matches === [1, 0]) {
                return true;
            }

            // Redis also returns zeros for a missing filter.
            if ($matches === [0, 0] && $redis->exists(self::KEY) === 1) {
                return false;
            }
        } catch (RedisException $exception) {
            report($exception);
        }

        return null;
    }
}
