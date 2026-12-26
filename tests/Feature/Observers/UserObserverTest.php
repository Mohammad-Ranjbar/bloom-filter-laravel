<?php

use App\Models\User;
use App\UsernameBloomFilter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

uses(LazilyRefreshDatabase::class);

it('adds committed names and leaves shared bits alone on rename and deletion', function () {
    app(UsernameBloomFilter::class)->rebuild(fn (): int => 0);
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->with('bloom')->twice()->andReturn($redis);
    $redis->shouldReceive('rawCommand')->once()->with('BF.INSERT', UsernameBloomFilter::KEY, 'NOCREATE', 'ITEMS', 'ali')->andReturn([1]);
    $redis->shouldReceive('rawCommand')->once()->with('BF.INSERT', UsernameBloomFilter::KEY, 'NOCREATE', 'ITEMS', 'reza')->andReturn([0]);

    $user = User::factory()->create(['username' => 'Ali']);
    $user->update(['first_name' => 'Alex']);
    $user->update(['username' => 'Reza']);
    $user->delete();

    $this->assertDatabaseMissing('users', ['id' => $user->id]);
});

it('does not send a rolled back username to Redis', function () {
    app(UsernameBloomFilter::class)->rebuild(fn (): int => 0);
    Redis::shouldReceive('connection')->never();

    DB::beginTransaction();
    User::factory()->create(['username' => 'ali']);
    DB::rollBack();

    $this->assertDatabaseMissing('users', ['username' => 'ali']);
});

it('keeps new users and ignores stale negatives until a successful rebuild', function (bool $offline) {
    $filter = app(UsernameBloomFilter::class);
    $filter->rebuild(fn (): int => 0);
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->once()->andReturn($redis);
    if ($offline) {
        $redis->shouldReceive('rawCommand')->andThrow(new RedisException('Offline'));
    } else {
        $redis->shouldReceive('rawCommand')->andReturn(false);
    }

    User::factory()->create(['username' => 'ali']);

    $this->artisan('users:check-username', ['username' => 'ali'])->expectsOutput('Taken.')->assertSuccessful();
    $filter->rebuild(fn (): int => 1);
    expect($filter->mightContain('ali'))->toBeNull();
})->with([true, false]);

it('does not use a partial snapshot during a rebuild', function () {
    $filter = app(UsernameBloomFilter::class);
    $filter->rebuild(fn (): int => 0);
    Redis::shouldReceive('connection')->never();

    $filter->rebuild(function () use ($filter): int {
        expect($filter->mightContain('ali'))->toBeNull();

        return 0;
    });
});

it('stays on the database if a write invalidated the in-progress rebuild', function () {
    $filter = app(UsernameBloomFilter::class);
    Redis::shouldReceive('connection')->never();

    $filter->rebuild(function () use ($filter): int {
        $filter->invalidate();

        return 0;
    });

    expect($filter->mightContain('ali'))->toBeNull();
});
