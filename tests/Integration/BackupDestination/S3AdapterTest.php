<?php

declare(strict_types=1);

namespace App\Tests\Integration\BackupDestination;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Service\BackupDestinationFailureClassifier;
use App\Tests\Support\RealBackupDestinationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('backup-destinations')]
class S3AdapterTest extends TestCase
{
    use RealBackupDestinationTrait;

    private BackupDestination $destination;

    private BackupDestinationFailureClassifier $classifier;

    protected function setUp(): void
    {
        $this->destination = $this->resolveRealDestination($this->readRealDestinationDsnOrSkip(self::S3_DSN_VARIABLE));
        $this->classifier = new BackupDestinationFailureClassifier();
    }

    public function testWritesListsAndDeletesUnderThePrefix(): void
    {
        $prefix = $this->getS3ConnectionSettings($this->destination)->prefix;
        $this->assertNotSame('', $prefix);
        $filesystem = $this->createRealFilesystem($this->destination);
        $wholeBucketFilesystem = $this->createRealFilesystem($this->replaceS3ConnectionSettings($this->destination, ['prefix' => '']));
        $testFileName = $this->generateUniqueTestFileName();
        $testFileContents = random_bytes(1500);

        $filesystem->write($testFileName, $testFileContents);
        $fileSizesAfterWrite = $this->listFileSizesByPath($filesystem);
        $bucketContainsThePrefixedFile = $wholeBucketFilesystem->fileExists($prefix . '/' . $testFileName);
        $filesystem->delete($testFileName);
        $fileSizesAfterDelete = $this->listFileSizesByPath($filesystem);

        $this->assertSame(strlen($testFileContents), $fileSizesAfterWrite[$testFileName] ?? null);
        $this->assertTrue($bucketContainsThePrefixedFile);
        $this->assertArrayNotHasKey($testFileName, $fileSizesAfterDelete);
    }

    public function testAMissingBucketIsClassifiedAsBucketNotFound(): void
    {
        $destination = $this->replaceS3ConnectionSettings($this->destination, ['bucket' => 'missing-bucket-' . bin2hex(random_bytes(4))]);
        $filesystem = $this->createRealFilesystem($destination);

        $failure = $this->catchFailureOf(fn () => $this->listFileSizesByPath($filesystem));

        $this->assertSame(BackupDestinationFailure::BucketNotFound, $this->classifier->classify($failure));
    }

    public function testAnUnreachableEndpointIsClassifiedAsUnreachableBeforeTheBudgetEnds(): void
    {
        $destination = $this->replaceS3ConnectionSettings($this->destination, ['endpoint' => sprintf('http://%s:9090', self::UNREACHABLE_HOST)]);
        $filesystem = $this->createRealFilesystem($destination);
        $startedAt = hrtime(true);

        $failure = $this->catchFailureOf(static fn () => $filesystem->write('unreachable.txt', 'never sent'));

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1e9;
        $this->assertSame(BackupDestinationFailure::Unreachable, $this->classifier->classify($failure));
        $this->assertLessThan(10, $elapsedSeconds);
    }

    private function getS3ConnectionSettings(BackupDestination $destination): S3ConnectionSettings
    {
        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(S3ConnectionSettings::class, $connectionSettings);

        return $connectionSettings;
    }
}
