<?php

namespace App\Providers;

use App\Models\ContactRequest;
use App\Models\Customer;
use App\Observers\ContactRequestObserver;
use App\Observers\CustomerObserver;
use Filament\Forms\Components\DateTimePicker;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // URL::forceScheme('https');
        Customer::observe(CustomerObserver::class);
        ContactRequest::observe(ContactRequestObserver::class);

        // У БД час зберігається в UTC, а в адмінці показуємо й вводимо київський.
        // Лише для полів з часом: дату без часу (дата народження) зсув на добу зіпсував би.
        DateTimePicker::configureUsing(fn (DateTimePicker $picker) => $picker
            ->timezone(fn (DateTimePicker $component) => $component->hasTime() ? 'Europe/Kyiv' : null));
        TextColumn::configureUsing(fn (TextColumn $column) => $column
            ->timezone(fn (TextColumn $column) => $column->isDateTime() ? 'Europe/Kyiv' : null));
    }
}
