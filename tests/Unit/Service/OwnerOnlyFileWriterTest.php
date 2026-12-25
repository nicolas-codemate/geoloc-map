<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\OwnerOnlyFileWriter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

class OwnerOnlyFileWriterTest extends TestCase
{
    private const string TEMPORARY_FILE_PREFIX = '.tmp-written-';

    private Filesystem $filesystem;

    private string $directoryPath;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directoryPath = $this->filesystem->tempnam(sys_get_temp_dir(), 'geoloc_map_writer_test_');
        $this->filesystem->remove($this->directoryPath);
        $this->filesystem->mkdir($this->directoryPath);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directoryPath);
    }

    public function testWithoutOverwriteALinkToNothingIsNotReplaced(): void
    {
        $filePath = $this->directoryPath . '/written';
        symlink($this->directoryPath . '/missing-target', $filePath);

        try {
            (new OwnerOnlyFileWriter($this->filesystem))->writeThroughTemporaryFile($filePath, self::TEMPORARY_FILE_PREFIX, "new\n", overwrite: false);
            $this->fail('A write without overwrite must refuse a path that exists.');
        } catch (IOException $ioException) {
            $this->assertStringContainsString($filePath, $ioException->getMessage());
        }

        $this->assertTrue(is_link($filePath));
        $this->assertFileDoesNotExist($this->directoryPath . '/missing-target');
        $this->assertSame([], glob($this->directoryPath . '/' . self::TEMPORARY_FILE_PREFIX . '*'));
    }
}
