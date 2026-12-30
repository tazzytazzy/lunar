<?php

namespace Lunar\Tests\Panel\Fixtures\Customers;

use Illuminate\Foundation\Auth\User;

class AlternateAccount extends User
{
    protected $table = 'panel_test_accounts';

    public $timestamps = false;

    public function getForeignKey()
    {
        return 'user_id';
    }

    public function getNameAttribute(): string
    {
        return $this->display_name;
    }
}
