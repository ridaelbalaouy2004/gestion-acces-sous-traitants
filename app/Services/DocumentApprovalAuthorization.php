<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentApprovalAuthorization
{
    public function assertCanApprove(User $manager, HasMany $versions): void
    {
        abort_unless(
            $this->canApprove($manager, $versions),
            409,
            'Vous ne pouvez pas valider un document que vous avez vous-même déposé.',
        );
    }

    public function canApprove(User $manager, HasMany $versions): bool
    {
        return $manager->isPrimaryManager()
            || ! $versions->where('is_current', true)->where('uploaded_by', $manager->getKey())->exists();
    }
}
