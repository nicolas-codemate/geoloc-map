<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use App\Security\AdministratorLoginRateLimiter;
use FilesystemIterator;
use Psr\Cache\CacheItemPoolInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

class LoginRateLimiterCleanupTest extends KernelTestCase
{
    private const int DISTINCT_CLIENT_ADDRESSES_COUNT = 300;

    private const string LOCK_FILE_NAME_GLOB = 'sf.administrator_login-10.0.*.lock';

    private CacheItemPoolInterface $rateLimiterCachePool;

    protected function setUp(): void
    {
        self::bootKernel();

        $rateLimiterCachePool = static::getContainer()->get('cache.rate_limiter');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCachePool);
        $this->rateLimiterCachePool = $rateLimiterCachePool;
        $this->rateLimiterCachePool->clear();

        // The date of the next prune is shared by every kernel of the test run, so an earlier request may have pushed it back.
        $applicationCachePool = static::getContainer()->get('cache.app');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $applicationCachePool);
        $applicationCachePool->deleteItem(ExpiredCacheEntriesPruningListener::NEXT_PRUNE_AT_CACHE_KEY);
    }

    protected function tearDown(): void
    {
        $this->rateLimiterCachePool->clear();

        parent::tearDown();
    }

    public function testThreeHundredClientAddressesLeaveNoLockFileAndTheirExpiredEntriesArePruned(): void
    {
        $this->assertLockFileGlobMatchesTheFilesOfAStoreWithoutRemoval();

        $cacheFilesBeforeLogins = $this->listPoolFiles();
        $this->consumeTheLoginLimitOfDistinctClientAddresses();
        $createdCacheFiles = array_values(array_diff($this->listPoolFiles(), $cacheFilesBeforeLogins));

        $this->assertCount(self::DISTINCT_CLIENT_ADDRESSES_COUNT, $createdCacheFiles);
        $this->assertSame([], $this->listLockFiles());

        // The window of the limiter cannot elapse inside a test: each entry gets an expiry date in the past instead.
        $this->makeCacheFilesExpired($createdCacheFiles);
        $pruningListener = static::getContainer()->get(ExpiredCacheEntriesPruningListener::class);
        $this->assertInstanceOf(ExpiredCacheEntriesPruningListener::class, $pruningListener);
        $pruningListener->pruneExpiredEntriesWhenDue();

        $this->assertSame([], array_values(array_intersect($createdCacheFiles, $this->listPoolFiles())));
    }

    private function assertLockFileGlobMatchesTheFilesOfAStoreWithoutRemoval(): void
    {
        $lockFactoryKeepingFiles = new LockFactory(new FlockStore($this->getLockDirectory()));
        $lock = $lockFactoryKeepingFiles->createLock('administrator_login-10.0.0.1');
        $lock->acquire();
        $lock->release();

        $lockFilesLeftByAStoreWithoutRemoval = $this->listLockFiles();
        $this->assertCount(1, $lockFilesLeftByAStoreWithoutRemoval);
        unlink($lockFilesLeftByAStoreWithoutRemoval[0]);
    }

    private function consumeTheLoginLimitOfDistinctClientAddresses(): void
    {
        $administratorLoginRateLimiter = static::getContainer()->get(AdministratorLoginRateLimiter::class);
        $this->assertInstanceOf(AdministratorLoginRateLimiter::class, $administratorLoginRateLimiter);

        for ($addressIndex = 0; $addressIndex < self::DISTINCT_CLIENT_ADDRESSES_COUNT; ++$addressIndex) {
            $clientAddress = sprintf('10.0.%d.%d', intdiv($addressIndex, 256), $addressIndex % 256);
            $administratorLoginRateLimiter->consume(Request::create('/admin/login', 'POST', server: ['REMOTE_ADDR' => $clientAddress]));
        }
    }

    /**
     * @param list<string> $cacheFiles
     */
    private function makeCacheFilesExpired(array $cacheFiles): void
    {
        foreach ($cacheFiles as $cacheFile) {
            $cacheFileContent = (string) file_get_contents($cacheFile);
            $contentAfterExpiryLine = substr($cacheFileContent, (int) strpos($cacheFileContent, "\n"));
            file_put_contents($cacheFile, (time() - 1) . $contentAfterExpiryLine);
        }
    }

    /**
     * @return list<string>
     */
    private function listPoolFiles(): array
    {
        $cacheDirectory = static::getContainer()->getParameter('kernel.cache_dir');
        $this->assertIsString($cacheDirectory);
        $poolsDirectory = $cacheDirectory . '/pools';
        if (!is_dir($poolsDirectory)) {
            return [];
        }

        $poolFiles = [];
        $directoryIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($poolsDirectory, FilesystemIterator::SKIP_DOTS));
        foreach ($directoryIterator as $fileInfo) {
            if ($fileInfo->isFile()) {
                $poolFiles[] = $fileInfo->getPathname();
            }
        }

        return $poolFiles;
    }

    /**
     * @return list<string>
     */
    private function listLockFiles(): array
    {
        $lockFiles = glob($this->getLockDirectory() . '/' . self::LOCK_FILE_NAME_GLOB);
        $this->assertIsArray($lockFiles);

        return $lockFiles;
    }

    private function getLockDirectory(): string
    {
        $projectDirectory = static::getContainer()->getParameter('kernel.project_dir');
        $this->assertIsString($projectDirectory);

        return sys_get_temp_dir() . '/symfony-lock/' . hash('xxh64', $projectDirectory);
    }
}
