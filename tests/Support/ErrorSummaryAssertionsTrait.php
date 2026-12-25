<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;

trait ErrorSummaryAssertionsTrait
{
    private function assertErrorSummaryIsFocusedAndLinksToExistingElements(Crawler $crawler, string $expectedTitle, int $expectedErrorCount): void
    {
        $summary = $crawler->filter('[data-form-error-summary]');
        $this->assertCount(1, $summary);

        $summaryNode = $summary->getNode(0);
        $this->assertNotNull($summaryNode);
        $this->assertTrue($summaryNode->hasAttribute('autofocus'));
        $this->assertSame('-1', $summary->attr('tabindex'));

        $errorCountLabel = $expectedErrorCount > 1 ? 'erreurs' : 'erreur';
        $this->assertSame(
            sprintf("%s\u{202F}: %d %s à corriger", $expectedTitle, $expectedErrorCount, $errorCountLabel),
            $summary->filter('h2')->text(),
        );

        $links = $summary->filter('a');
        $this->assertCount($expectedErrorCount, $links);
        foreach ($links as $link) {
            $targetId = ltrim($link->getAttribute('href'), '#');
            $this->assertNotSame('', $targetId);
            $this->assertCount(1, $crawler->filter(sprintf('[id="%s"]', $targetId)), 'No element has the id ' . $targetId);
        }
    }

    private function assertNoErrorSummary(Crawler $crawler): void
    {
        $this->assertCount(0, $crawler->filter('[data-form-error-summary]'));
    }
}
