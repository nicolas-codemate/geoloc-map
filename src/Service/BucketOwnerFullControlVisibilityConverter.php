<?php

declare(strict_types=1);

namespace App\Service;

use AsyncAws\S3\Enum\ObjectCannedACL;
use AsyncAws\S3\ValueObject\Grant;
use League\Flysystem\AsyncAwsS3\VisibilityConverter;
use League\Flysystem\Visibility;

/**
 * The adapter sends an ACL with every upload, and a bucket with ACLs disabled (the AWS default since 2023) accepts only this one.
 */
final readonly class BucketOwnerFullControlVisibilityConverter implements VisibilityConverter
{
    public function visibilityToAcl(string $visibility): string
    {
        return ObjectCannedACL::BUCKET_OWNER_FULL_CONTROL;
    }

    /**
     * @param Grant[] $grants
     */
    public function aclToVisibility(array $grants): string
    {
        return Visibility::PRIVATE;
    }

    public function defaultForDirectories(): string
    {
        return Visibility::PRIVATE;
    }
}
