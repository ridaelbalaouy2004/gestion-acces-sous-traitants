<?php

namespace Tests;

use App\Models\ManagerSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function assertHtmlDetailsAreCollapsed(string $html, string $summaryText): void
    {
        $detailsCount = preg_match_all('/<details\b([^>]*)>(.*?)<\/details>/is', $html, $details, PREG_SET_ORDER);
        $this->assertNotFalse($detailsCount);

        $matchingDetails = array_filter(
            $details,
            fn (array $detail): bool => str_contains($detail[2], $summaryText),
        );
        $this->assertNotEmpty($matchingDetails, "Expected to find a details section titled {$summaryText}.");

        foreach ($matchingDetails as $detail) {
            $this->assertSame(0, preg_match('/(?:^|\s)open(?:\s|=|$)/i', $detail[1]));
            $this->assertSame(0, preg_match('/(?:^|\s)name(?:\s|=|$)/i', $detail[1]));
            $this->assertSame(
                1,
                preg_match('/<summary\b[^>]*>.*?'.preg_quote($summaryText, '/').'.*?<\/summary>/is', $detail[2]),
            );
        }
    }

    protected function designatePrimaryManagerForLegacyTests(User $manager): void
    {
        ManagerSettings::query()
            ->whereKey(ManagerSettings::SINGLETON_ID)
            ->whereNull('principal_user_id')
            ->update(['principal_user_id' => $manager->getKey()]);
    }
}
