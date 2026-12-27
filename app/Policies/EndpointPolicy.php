<?php

namespace App\Policies;

use App\Models\Endpoint;
use App\Models\User;

/**
 * Every endpoint action is restricted to its owner. Non-owners receive a 404
 * from controller/Livewire route model binding and a 403 from policy checks.
 */
class EndpointPolicy
{
    public function view(User $user, Endpoint $endpoint): bool
    {
        return $endpoint->user_id === $user->id;
    }

    public function update(User $user, Endpoint $endpoint): bool
    {
        return $endpoint->user_id === $user->id;
    }

    public function delete(User $user, Endpoint $endpoint): bool
    {
        return $endpoint->user_id === $user->id;
    }

    public function check(User $user, Endpoint $endpoint): bool
    {
        return $endpoint->user_id === $user->id;
    }

    public function viewHistory(User $user, Endpoint $endpoint): bool
    {
        return $endpoint->user_id === $user->id;
    }
}
