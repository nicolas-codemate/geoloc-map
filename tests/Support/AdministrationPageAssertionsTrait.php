<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;

trait AdministrationPageAssertionsTrait
{
    private function assertBreadcrumbLeadsBackTo(Crawler $crawler, string $expectedParentLabel, string $expectedParentHref, string $expectedCurrentLabel): void
    {
        $breadcrumbLinks = $crawler->filter('ol.breadcrumb[aria-label="Fil d\'Ariane"] a');
        $this->assertCount(1, $breadcrumbLinks);
        $this->assertSame($expectedParentLabel, $breadcrumbLinks->text());
        $this->assertSame($expectedParentHref, $breadcrumbLinks->attr('href'));
        self::assertSelectorTextSame('ol.breadcrumb li:last-child', $expectedCurrentLabel);
    }

    private function findFirstControlOfTheEndAlignedButtonRow(Crawler $container): Crawler
    {
        return $container->filter('.button-row.align-end')->children('a, button, form')->first();
    }

    private function assertCancelIsTheFirstControlOfTheEndAlignedButtonRow(Crawler $container): Crawler
    {
        $firstControl = $this->findFirstControlOfTheEndAlignedButtonRow($container);
        $this->assertSame('Annuler', $firstControl->text());

        return $firstControl;
    }
}
