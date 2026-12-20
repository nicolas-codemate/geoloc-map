<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\DataDirectoryMountCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class DataDirectoryMountCheckTest extends TestCase
{
    private string $temporaryDirectory;

    protected function setUp(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir() . '/geoloc_map_mount_check_' . uniqid();
        mkdir($this->temporaryDirectory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->temporaryDirectory);
    }

    public function testDirectoryListedAsAMountPointIsOne(): void
    {
        $dataDirectory = $this->createDirectory('data');
        $mountInfoFilePath = $this->writeMountInfo(['/', $this->temporaryDirectory, $dataDirectory]);

        $this->assertTrue($this->createMountCheck($mountInfoFilePath)->isMountPoint($dataDirectory));
    }

    public function testDirectoryWhoseParentOnlyIsAMountPointIsNotOne(): void
    {
        $dataDirectory = $this->createDirectory('data');
        $mountInfoFilePath = $this->writeMountInfo(['/', $this->temporaryDirectory]);

        $this->assertFalse($this->createMountCheck($mountInfoFilePath)->isMountPoint($dataDirectory));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mountPointSuffixAfterTheDataDirectoryPathProvider(): iterable
    {
        yield 'a directory below the data directory' => ['/backups'];
        yield 'a sibling whose name starts with the name of the data directory' => ['-old'];
    }

    #[DataProvider('mountPointSuffixAfterTheDataDirectoryPathProvider')]
    public function testDirectoryIsNotAMountPointWhenOnlyAPathStartingWithItsOwnIsOne(string $mountPointSuffix): void
    {
        $dataDirectory = $this->createDirectory('data');
        $mountInfoFilePath = $this->writeMountInfo(['/', $dataDirectory . $mountPointSuffix]);

        $this->assertFalse($this->createMountCheck($mountInfoFilePath)->isMountPoint($dataDirectory));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function directoryNameEscapedInTheMountTableProvider(): iterable
    {
        yield 'space' => ['geoloc data'];
        yield 'tab' => ["geoloc\tdata"];
        yield 'line break' => ["geoloc\ndata"];
        yield 'backslash' => ['geoloc\data'];
    }

    #[DataProvider('directoryNameEscapedInTheMountTableProvider')]
    public function testMountPointHoldingAnEscapedCharacterIsReadFromItsEscapedForm(string $directoryName): void
    {
        $dataDirectory = $this->createDirectory($directoryName);
        $mountInfoFilePath = $this->writeMountInfo(['/', $this->escapeAsTheMountTableDoes($dataDirectory)]);

        $this->assertTrue($this->createMountCheck($mountInfoFilePath)->isMountPoint($dataDirectory));
    }

    public function testPathIsResolvedBeforeTheComparison(): void
    {
        $dataDirectory = $this->createDirectory('data');
        $mountInfoFilePath = $this->writeMountInfo([$dataDirectory]);

        $this->assertTrue($this->createMountCheck($mountInfoFilePath)->isMountPoint($this->temporaryDirectory . '/./data/'));
    }

    public function testUnreadableMountTableGivesNoAnswer(): void
    {
        $dataDirectory = $this->createDirectory('data');

        $this->assertNull($this->createMountCheck($this->temporaryDirectory . '/missing-mountinfo')->isMountPoint($dataDirectory));
    }

    public function testMissingDirectoryGivesNoAnswer(): void
    {
        $mountInfoFilePath = $this->writeMountInfo(['/']);

        $this->assertNull($this->createMountCheck($mountInfoFilePath)->isMountPoint($this->temporaryDirectory . '/missing'));
    }

    private function createDirectory(string $directoryName): string
    {
        $directoryPath = $this->temporaryDirectory . '/' . $directoryName;
        mkdir($directoryPath);

        return $directoryPath;
    }

    /**
     * The mount table writes a space, a tab, a line break and a backslash as a backslash followed by their three-digit octal code.
     */
    private function escapeAsTheMountTableDoes(string $mountPoint): string
    {
        return strtr($mountPoint, ['\\' => '\134', ' ' => '\040', "\t" => '\011', "\n" => '\012']);
    }

    /**
     * @param list<string> $escapedMountPoints
     */
    private function writeMountInfo(array $escapedMountPoints): string
    {
        $mountInfoLines = [];
        foreach ($escapedMountPoints as $mountIndex => $escapedMountPoint) {
            $mountInfoLines[] = sprintf('%d 1 8:1 /var/lib/docker/volumes/data/_data %s rw,relatime master:1 - ext4 /dev/sda1 rw', 100 + $mountIndex, $escapedMountPoint);
        }

        $mountInfoFilePath = $this->temporaryDirectory . '/mountinfo';
        file_put_contents($mountInfoFilePath, implode("\n", $mountInfoLines) . "\n");

        return $mountInfoFilePath;
    }

    private function createMountCheck(string $mountInfoFilePath): DataDirectoryMountCheck
    {
        return new DataDirectoryMountCheck($mountInfoFilePath, new Filesystem());
    }
}
