<?php

namespace App\Services\Community;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who may speak for a store. Today that is the store's owner and anyone who belongs to a team the owner owns (the
 * Jetstream team the store owner leads, which InfoDot company sync fills with the company's people). When the
 * store-staff workstream lands its own roles, this is the one place to narrow it.
 */
class StoreMembers
{
    public function canSpeakFor(User $user, Store $store): bool
    {
        if ($store->owner_id === $user->id) {
            return true;
        }

        return DB::table('team_user')
            ->join('teams', 'teams.id', '=', 'team_user.team_id')
            ->where('teams.user_id', $store->owner_id)
            ->where('team_user.user_id', $user->id)
            ->exists();
    }

    /**
     * Everyone who speaks for a store: its owner and the members of a team the owner leads. Used to tell them about a shopper's message.
     *
     * @return Collection<int, User>
     */
    public function people(Store $store): Collection
    {
        return $this->peopleOf((int) $store->owner_id);
    }

    /**
     * The same, from the owner's id (an order line only keeps the seller's id). EA-8 E-2: a notice for "the seller" goes to
     * everyone who can act for the store, not only the one account that opened it.
     *
     * @return Collection<int, User>
     */
    public function peopleOf(int $ownerId): Collection
    {
        $teamUserIds = DB::table('team_user')
            ->join('teams', 'teams.id', '=', 'team_user.team_id')
            ->where('teams.user_id', $ownerId)
            ->pluck('team_user.user_id');

        return User::query()->whereIn('id', $teamUserIds->push($ownerId)->unique()->all())->get();
    }

    public function isOperator(User $user): bool
    {
        return (bool) $user->is_platform_operator;
    }
}
