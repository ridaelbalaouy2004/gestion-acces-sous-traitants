<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

trait HasDocumentVersionDates
{
    public function effectiveIssuedAt(): ?Carbon
    {
        $currentVersion = $this->currentVersionForDateAttributes();

        if ($currentVersion !== null) {
            return $currentVersion->issued_at instanceof Carbon ? $currentVersion->issued_at : null;
        }

        $legacyDate = $this->getAttribute('issued_at');

        return $legacyDate instanceof Carbon ? $legacyDate : null;
    }

    public function effectiveExpiresAt(): ?Carbon
    {
        $currentVersion = $this->currentVersionForDateAttributes();

        if ($currentVersion !== null) {
            return $currentVersion->expires_at instanceof Carbon ? $currentVersion->expires_at : null;
        }

        $legacyDate = $this->getAttribute('expires_at');

        return $legacyDate instanceof Carbon ? $legacyDate : null;
    }

    private function currentVersionForDateAttributes(): ?Model
    {
        if ($this->relationLoaded('currentVersion')) {
            $currentVersion = $this->getRelation('currentVersion');

            return $currentVersion instanceof Model ? $currentVersion : null;
        }

        if ($this->relationLoaded('versions')) {
            return $this->getRelation('versions')
                ->where('is_current', true)
                ->sortByDesc('version')
                ->first();
        }

        return $this->currentVersion()->first();
    }
}
