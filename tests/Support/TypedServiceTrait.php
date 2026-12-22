<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * For KernelTestCase classes.
 */
trait TypedServiceTrait
{
    /**
     * @template T of object
     *
     * @param class-string<T> $serviceClass
     * @param string|null $serviceId null when the class is the id of the service
     *
     * @return T
     */
    protected function getService(string $serviceClass, ?string $serviceId = null): object
    {
        $service = static::getContainer()->get($serviceId ?? $serviceClass);
        $this->assertInstanceOf($serviceClass, $service);

        return $service;
    }
}
