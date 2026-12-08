<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\BackupDestinationType;
use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use PHPUnit\Framework\TestCase;

class BackupDestinationTest extends TestCase
{
    public function testTheStatusFileKeyOfAnSftpDestinationIsItsDescription(): void
    {
        $destination = new BackupDestination(1, BackupDestinationType::Sftp, 'backup.example.com:22', '/srv/geoloc', new SftpConnectionSettings('backup.example.com', 22, 'tester', 'secret', null, null, null, '/srv/geoloc'));

        $this->assertSame('sftp://backup.example.com:22/srv/geoloc', $destination->getStatusFileKey());
        $this->assertSame($destination->describe(), $destination->getStatusFileKey());
    }

    public function testTheStatusFileKeyOfAnS3DestinationIsItsDescription(): void
    {
        $destination = new BackupDestination(2, BackupDestinationType::S3, 's3.eu-west-3.amazonaws.com', '/bucket/prefix', new S3ConnectionSettings('bucket', 'prefix', 'eu-west-3', null, false, 'access', 'secret'));

        $this->assertSame('s3://s3.eu-west-3.amazonaws.com/bucket/prefix', $destination->getStatusFileKey());
        $this->assertSame($destination->describe(), $destination->getStatusFileKey());
    }

    public function testTheStatusFileKeyOfTheEmailDestinationDoesNotDependOnItsRecipients(): void
    {
        $destinationOfTwoRecipients = new BackupDestination(3, BackupDestinationType::Email, 'backup@example.org,ops@example.com', '', new EmailConnectionSettings(['backup@example.org', 'ops@example.com'], 'geoloc@example.fr'));
        $destinationOfOneRecipient = new BackupDestination(3, BackupDestinationType::Email, 'ops@example.com', '', new EmailConnectionSettings(['ops@example.com'], 'geoloc@example.fr'));

        $this->assertSame('email://', $destinationOfTwoRecipients->getStatusFileKey());
        $this->assertSame('email://', $destinationOfOneRecipient->getStatusFileKey());
        $this->assertSame('email://ops@example.com', $destinationOfOneRecipient->describe());
    }
}
