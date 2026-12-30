<?php

declare(strict_types=1);

namespace PayzenEmbedded\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The order loop reads the orders of the signed-in customer unless told otherwise, and nobody is one in the back
 * office: a template that shows the order of a transaction there has to ask for any customer.
 */
final class BackOfficeOrderLinkTest extends TestCase
{
    public function testTheOrderLoopsOfTheBackOfficeAskForAnyCustomer(): void
    {
        $loops = [];

        foreach (glob(__DIR__ . '/../templates/backOffice/default/payzen-embedded/*.html') ?: [] as $template) {
            preg_match_all('/\{loop [^}]*type="order"[^}]*\}/', (string) file_get_contents($template), $matches);
            array_push($loops, ...$matches[0]);
        }

        self::assertNotEmpty($loops);

        foreach ($loops as $loop) {
            self::assertMatchesRegularExpression('/ customer=("\*"|\$)/', $loop);
        }
    }
}
