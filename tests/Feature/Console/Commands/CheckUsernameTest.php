<?php

use App\Models\User;
use App\UsernameBloomFilter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(LazilyRefreshDatabase::class);

it('skips the database for a confirmed negative in the snapshot', function () {
    app(UsernameBloomFilter::class)->rebuild(fn (): int => 0);
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->with('bloom')->andReturn($redis);
    $redis->shouldReceive('rawCommand')->once()->with('BF.MEXISTS', 'users:usernames:v2', 'ali', ':contains-unicode:')->andReturn([0, 0]);
    $redis->shouldReceive('exists')->once()->with('users:usernames:v2')->andReturn(1);

    $this->expectsDatabaseQueryCount(0);
    $this->artisan('users:check-username', ['username' => 'ALi  '])
        ->expectsOutput('Available in the Bloom snapshot. Database skipped.')
        ->assertSuccessful();
});

it('checks the database when the filter cannot rule out a match', function (array|false $matches, bool $taken) {
    if ($taken) {
        User::factory()->create(['username' => 'ali']);
    }

    app(UsernameBloomFilter::class)->rebuild(fn (): int => 0);
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->with('bloom')->andReturn($redis);
    $redis->shouldReceive('rawCommand')->once()->andReturn($matches);
    $redis->shouldReceive('exists')->andReturn(0);

    $this->artisan('users:check-username', ['username' => 'ali'])
        ->expectsOutput($taken ? 'Taken.' : 'Available.')
        ->assertSuccessful();
})->with([
    'existing username' => [[1, 0], true],
    'false positive' => [[1, 0], false],
    'missing filter' => [[0, 0], true],
    'Unicode in snapshot' => [[0, 1], true],
    'Redis error' => [false, true],
]);

it('uses the database when Redis is offline', function () {
    User::factory()->create(['username' => 'ali']);
    app(UsernameBloomFilter::class)->rebuild(fn (): int => 0);
    Redis::shouldReceive('connection')->andThrow(new RedisException('Offline'));

    $this->artisan('users:check-username', ['username' => 'ali'])
        ->expectsOutput('Taken.')
        ->assertSuccessful();
});

it('leaves Unicode comparisons to the database', function () {
    User::factory()->create(['username' => 'علی']);
    Redis::shouldReceive('connection')->never();

    $this->artisan('users:check-username', ['username' => 'علی'])
        ->expectsOutput('Taken.')
        ->assertSuccessful();
});
