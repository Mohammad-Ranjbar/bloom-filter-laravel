<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

it('publishes the filter after verifying every username including already positive entries', function () {
    $users = User::factory(2)->create();
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->with('bloom')->andReturn($redis);
    $redis->shouldReceive('rawCommand')->once()->with('BF.RESERVE', Mockery::pattern('/^users:usernames:v2:building:/'), 0.01, 2)->andReturnTrue();
    $redis->shouldReceive('rawCommand')->once()->with('BF.MADD', Mockery::type('string'), ...$users->pluck('username')->map(fn (string $name): string => strtolower($name)))->andReturn([1, 0]);
    $redis->shouldReceive('rawCommand')->once()->with('BF.MEXISTS', Mockery::type('string'), ...$users->pluck('username')->map(fn (string $name): string => strtolower($name)))->andReturn([1, 1]);
    $redis->shouldReceive('rename')->once()->with(Mockery::type('string'), 'users:usernames:v2')->andReturnTrue();
    $redis->shouldReceive('del')->once();

    $this->artisan('users:build-bloom')->expectsOutput('Verified usernames: 2. Batches: 1.')->assertSuccessful();
});

it('keeps the previous filter if verification fails', function () {
    User::factory()->create();
    $redis = Mockery::mock();
    Redis::shouldReceive('connection')->with('bloom')->andReturn($redis);
    $redis->shouldReceive('rawCommand')->andReturn(true, [1], [0]);
    $redis->shouldNotReceive('rename');
    $redis->shouldReceive('del')->once();

    $this->artisan('users:build-bloom')->expectsOutput('Membership verification failed.')->assertFailed();
});
