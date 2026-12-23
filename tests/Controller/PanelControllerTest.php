<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Stock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class PanelControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');

        $metaData = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropSchema($metaData);
        $schemaTool->createSchema($metaData);
    }

    public function testFooterSplitsStocksAndMetals(): void
    {
        $this->em->persist($this->createStock('Apple', 'AAPL', ['AAPL'], 2.0, 100.0, 150.0, 140.0));
        $this->em->persist($this->createStock('Gold', 'metal:gold', ['metal:gold'], 1.0, 1000.0, 1200.0, 1100.0));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $rows = $crawler->filter('table.stocks tfoot tr');
        $this->assertCount(2, $rows);

        $this->assertSame('Aktien', trim($rows->eq(0)->filter('th')->text()));
        $this->assertStringContainsString('300', $rows->eq(0)->filter('td')->eq(0)->text());
        $this->assertStringContainsString('+50', $rows->eq(0)->filter('td')->eq(1)->text());

        $this->assertSame('Metalle', trim($rows->eq(1)->filter('th')->text()));
        $this->assertStringContainsString('1', $rows->eq(1)->filter('td')->eq(0)->text());
        $this->assertStringContainsString('200', $rows->eq(1)->filter('td')->eq(0)->text());
        $this->assertStringContainsString('+20', $rows->eq(1)->filter('td')->eq(1)->text());
    }

    public function testFooterHidesMetalsWhenEmpty(): void
    {
        $this->em->persist($this->createStock('Apple', 'AAPL', ['AAPL'], 2.0, 100.0, 150.0, 140.0));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $rows = $crawler->filter('table.stocks tfoot tr');
        $this->assertCount(1, $rows);
        $this->assertSame('Aktien', trim($rows->eq(0)->filter('th')->text()));
    }

    public function testFooterClassifiesMetalUsingSymbolFallback(): void
    {
        $this->em->persist($this->createStock('Silver', null, ['metal:silver'], 10.0, 20.0, 25.0, 24.0));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $rows = $crawler->filter('table.stocks tfoot tr');
        $this->assertCount(1, $rows);
        $this->assertSame('Metalle', trim($rows->eq(0)->filter('th')->text()));
        $this->assertStringContainsString('250', $rows->eq(0)->filter('td')->eq(0)->text());
    }

    public function testFooterOmittedWhenNoValuedPositions(): void
    {
        $this->em->persist($this->createStock('Watchlist Item', 'MSFT', ['MSFT'], null, null, 300.0, 290.0));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $this->assertCount(0, $crawler->filter('table.stocks tfoot'));
    }

    /**
     * @param string[] $symbols
     */
    private function createStock(
        string $name,
        ?string $currentPriceSymbol,
        array $symbols,
        ?float $quantity,
        ?float $initialPrice,
        float $currentPrice,
        float $lastDayPrice,
    ): Stock {
        $stock = new Stock();
        $stock
            ->setName($name)
            ->setCurrency('EUR')
            ->setCurrentPriceSymbol($currentPriceSymbol)
            ->setSymbols($symbols)
            ->setQuantity($quantity)
            ->setInitialPrice($initialPrice)
            ->setCurrentPrice($currentPrice)
            ->setLastDayPrice($lastDayPrice)
            ->setUpdatedAt(new \DateTime());

        return $stock;
    }
}
