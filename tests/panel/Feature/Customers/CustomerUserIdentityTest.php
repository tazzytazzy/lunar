<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Inertia\Testing\AssertableInertia as Assert;
use Lunar\Core\Models\Customer;
use Lunar\Core\Models\Staff;
use Lunar\Panel\Support\CustomerUserIdentity;
use Lunar\Tests\Core\Stubs\User;
use Lunar\Tests\Panel\Fixtures\Customers\AlternateAccount;
use Lunar\Tests\Panel\Fixtures\CustomerUserIdentityTestCase;

uses(CustomerUserIdentityTestCase::class);

it('uses the configured storefront identity for customer list, detail and search', function (bool $custom) {
    $this->actingAs(Staff::factory()->create(['admin' => true]), 'staff');

    $defaultAddress = 'default-account@example.test';
    $email = $custom ? 'custom-account@example.test' : $defaultAddress;
    $user = User::factory()->create(['name' => 'Storefront Account', 'email' => $defaultAddress]);
    $customer = Customer::factory()->create(['company_name' => null]);
    $customer->users()->attach($user);

    if ($custom) {
        // The Lunar pivot points at the original test users table. The alternate
        // provider resolves the same account ID from a table with no email column.
        (new AlternateAccount)->forceFill([
            'id' => $user->getKey(),
            'display_name' => 'Storefront Account',
            'contact_address' => $email,
        ])->save();

        config()->set('auth.providers.users.model', AlternateAccount::class);
        $this->app->instance(CustomerUserIdentity::class, new class extends CustomerUserIdentity
        {
            public function selectForDisplay(BelongsToMany $users, bool $includeName = false): void
            {
                $users->select(['panel_test_accounts.id', 'panel_test_accounts.contact_address', 'panel_test_accounts.display_name']);
            }

            public function whereEmailLike(Builder $users, string $pattern): void
            {
                $users->where('panel_test_accounts.contact_address', 'like', $pattern);
            }

            public function email(?Model $user): ?string
            {
                return $user?->contact_address;
            }
        });
    }

    $this->get(route('panel.customers.index', ['q' => $email]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('customers.data', 1)
            ->where('customers.data.0.id', $customer->id)
            ->where('customers.data.0.email', $email));

    $this->get(route('panel.customers.edit', $customer))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('users.0.name', 'Storefront Account')
            ->where('users.0.email', $email)
            ->where('visitedRecord.hint', $email));

    $this->getJson('/panel/search?'.http_build_query(['q' => $email, 'kinds' => ['customers']]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $customer->id)
        ->assertJsonPath('data.0.hint', $email);

    if ($custom) {
        $this->getJson('/panel/search?'.http_build_query(['q' => $defaultAddress, 'kinds' => ['customers']]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
})->with([
    'default users table' => [false],
    'storefront account table without an email column' => [true],
]);
