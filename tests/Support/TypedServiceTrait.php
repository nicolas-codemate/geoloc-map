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
     *
     * @return T
     */
    protected function getService(string $serviceClass): object
    {
        $service = static::getContainer()->get($serviceClass);
        $this->assertInstanceOf($serviceClass, $service);

        return $service;
    }
}
