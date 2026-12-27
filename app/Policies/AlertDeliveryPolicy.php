<?php

namespace App\Policies;

use App\Enums\DeliveryState;
use App\Models\AlertDelivery;
use App\Models\User;

class AlertDeliveryPolicy
{
    public function view(User $user, AlertDelivery $delivery): bool
    {
        return $delivery->user_id === $user->id;
    }

    /**
     * Only the owner may resolve an unknown delivery, and only while it is
     * unresolved and in the unknown state.
     */
    public function resolve(User $user, AlertDelivery $delivery): bool
    {
        return $delivery->user_id === $user->id
            && $delivery->state === DeliveryState::Unknown
            && $delivery->resolved_at === null;
    }
}
