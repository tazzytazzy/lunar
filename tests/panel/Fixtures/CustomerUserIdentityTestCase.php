<?php

namespace Lunar\Tests\Panel\Fixtures;

use Lunar\Tests\Panel\Fixtures\Customers\AlternateAccountServiceProvider;
use Lunar\Tests\Panel\TestCase;

class CustomerUserIdentityTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AlternateAccountServiceProvider::class,
        ];
    }
}
