<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class JsonModeCreatesNoDatabaseTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMapIsServedWithoutCreatingTheDataDirectory(): void
    {
        $temporarySqliteDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($temporarySqliteDirectory);
        $client = static::createClient();

        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $this->assertDirectoryDoesNotExist($temporarySqliteDirectory);
    }
}
