<?php

namespace App\Observers;

use App\Models\User;
use App\UsernameBloomFilter;

class UserObserver
{
    public function __construct(private UsernameBloomFilter $filter) {}

    public function created(User $user): void
    {
        $this->syncAfterCommit($user);
    }

    public function updated(User $user): void
    {
        if ($user->wasChanged('username')) {
            $this->syncAfterCommit($user);
        }
    }

    private function syncAfterCommit(User $user): void
    {
        $username = $user->username;

        $user->getConnection()->afterCommit(fn () => $this->filter->add($username));
    }
}
