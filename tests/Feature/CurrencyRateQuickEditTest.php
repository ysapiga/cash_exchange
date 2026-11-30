<?php

namespace Tests\Feature;

use App\Filament\Resources\CurrencyRateResource\Pages\ListCurrencyRates;
use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CurrencyRateQuickEditTest extends TestCase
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

        Http::fake(['bank.gov.ua/*' => Http::response([
            ['cc' => 'USD', 'rate' => 41.0],
            ['cc' => 'EUR', 'rate' => 45.0],
        ])]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    private function rate(string $code, float $buy, float $sell): CurrencyRate
    {
        return CurrencyRate::create([
            'currency_id' => Currency::factory()->create(['currency_code' => $code])->id,
            'price_to_buy' => $buy,
            'price_to_sell' => $sell,
            'position' => 0,
        ]);
    }

    public function test_inline_edit_saves_valid_rate(): void
    {
        $usd = $this->rate('USD', 40.5, 41.5);

        Livewire::test(ListCurrencyRates::class)
            ->call('updateTableColumnState', 'price_to_buy', (string) $usd->getKey(), '40.8');

        $this->assertEquals(40.8, (float) $usd->fresh()->price_to_buy);
    }

    public function test_inline_edit_rejects_buy_not_below_sell(): void
    {
        $usd = $this->rate('USD', 40.5, 41.5);

        Livewire::test(ListCurrencyRates::class)
            ->call('updateTableColumnState', 'price_to_buy', (string) $usd->getKey(), '42');

        $this->assertEquals(40.5, (float) $usd->fresh()->price_to_buy);
    }

    public function test_shift_bulk_action_moves_both_prices(): void
    {
        $usd = $this->rate('USD', 40.5, 41.5);
        $eur = $this->rate('EUR', 44.5, 45.5);

        Livewire::test(ListCurrencyRates::class)
            ->callTableBulkAction('shift', [$usd, $eur], ['side' => 'both', 'delta' => '-0.1']);

        $this->assertEquals([40.4, 41.4], [(float) $usd->fresh()->price_to_buy, (float) $usd->fresh()->price_to_sell]);
        $this->assertEquals([44.4, 45.4], [(float) $eur->fresh()->price_to_buy, (float) $eur->fresh()->price_to_sell]);
    }

    public function test_shift_skips_rates_that_would_cross(): void
    {
        $usd = $this->rate('USD', 40.5, 40.6);

        Livewire::test(ListCurrencyRates::class)
            ->callTableBulkAction('shift', [$usd], ['side' => 'buy', 'delta' => '0.2']);

        $this->assertEquals(40.5, (float) $usd->fresh()->price_to_buy);
    }

    public function test_from_nbu_applies_margins_and_skips_unknown_currency(): void
    {
        $usd = $this->rate('USD', 40, 42);
        $pln = $this->rate('PLN', 10, 11);

        Livewire::test(ListCurrencyRates::class)
            ->callTableBulkAction('fromNbu', [$usd, $pln], ['buy_margin' => 1, 'sell_margin' => 2]);

        $this->assertEquals([40.59, 41.82], [(float) $usd->fresh()->price_to_buy, (float) $usd->fresh()->price_to_sell]);
        $this->assertEquals(10, (float) $pln->fresh()->price_to_buy);
    }
}
