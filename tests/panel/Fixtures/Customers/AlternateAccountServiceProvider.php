<?php

namespace Lunar\Tests\Panel\Fixtures\Customers;

use Illuminate\Support\ServiceProvider;

class AlternateAccountServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
    }
}
