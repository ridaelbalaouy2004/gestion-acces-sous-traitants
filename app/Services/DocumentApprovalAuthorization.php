<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentApprovalAuthorization
{
    public function assertCanApprove(User $manager, HasMany $versions): void
    {
        if ($manager->isPrimaryManager()) {
            return;
        }

        abort_unless(
            ! $versions->where('is_current', true)->where('uploaded_by', $manager->getKey())->exists(),
            409,
            'Vous ne pouvez pas valider un document que vous avez vous-même déposé.',
        );
    }
}
