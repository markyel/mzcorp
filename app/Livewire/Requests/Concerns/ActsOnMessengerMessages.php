<?php

namespace App\Livewire\Requests\Concerns;

use App\Enums\RequestStatus;
use App\Enums\Role;

/** Кнопки под репликой клиента в мессенджере: права те же, что у «Разъединить» (SplitDialog). */
trait ActsOnMessengerMessages
{
    public function canSplitMessages(): bool
    {
        $user = auth()->user();
        $request = $this->request;
        if ($user === null || $request->status->isTerminal() || $request->status === RequestStatus::Pending) {
            return false;
        }

        return $user->hasAnyRole([Role::Admin->value, Role::Director->value, Role::HeadOfSales->value])
            || ($user->hasRole(Role::Manager->value) && $request->isAccessibleBy($user));
    }
}
