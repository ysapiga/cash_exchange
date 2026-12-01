<?php

namespace Tests\Feature;

use App\Filament\Resources\CustomersResource\Pages\EditCustomers;
use App\Filament\Resources\TransactionResource\Pages\CreateTransaction;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AdminTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = parent::createApplication();

        // Never let RefreshDatabase touch the real MySQL database.
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_new_transaction_defaults_to_kyiv_time(): void
    {
        // 10:00 UTC on a winter day is 12:00 in Kyiv.
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'UTC'));

        Livewire::test(CreateTransaction::class)
            ->assertFormSet(['performed_at' => '2026-12-01 12:00']);
    }

    public function test_date_of_birth_is_not_shifted_on_save(): void
    {
        $customer = Customer::create([
            'identifier' => '123',
            'name' => 'Test',
            'last_name' => 'Customer',
            'telephone' => '+380501234567',
            'email' => 'test@example.com',
            'date_of_birth' => '1990-05-10',
        ]);

        Livewire::test(EditCustomers::class, ['record' => $customer->getKey()])
            ->assertFormSet(['date_of_birth' => '1990-05-10'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('1990-05-10', Carbon::parse($customer->fresh()->date_of_birth)->toDateString());
    }
}
