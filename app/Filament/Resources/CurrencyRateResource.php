<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\CurrencyRateResource\Pages;
use App\Models\CurrencyRate;
use App\Services\NbuRates;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class CurrencyRateResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = CurrencyRate::class;

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $navigationLabel = 'Курс Валют';

    protected static ?string $modelLabel = 'Курс Валют';

    protected static ?string $pluralModelLabel = 'Курс Валют';

    protected static ?int $navigationSort = 20;

    /**
     * Відхилення від курсу НБУ (у %), після якого курс підсвічується як підозрілий.
     */
    private const NBU_DEVIATION_WARNING = 5;

    private static ?array $nbu = null;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('currency_id')
                    ->relationship('currency', 'currency_code')
                    ->required()
                    ->label('Валюта'),
                Forms\Components\TextInput::make('price_to_buy')
                    ->required()
                    ->numeric()
                    ->gt(0)
                    ->lt('price_to_sell')
                    ->validationMessages(['lt' => 'Купівля має бути меншою за продаж.'])
                    ->helperText(fn (?CurrencyRate $record) => self::nbuHint($record))
                    ->label('Ціна купівлі'),
                Forms\Components\TextInput::make('price_to_sell')
                    ->required()
                    ->numeric()
                    ->gt(0)
                    ->label('Ціна продажу'),
                Forms\Components\TextInput::make('position')
                    ->label('Позиція')
                    ->required()
                    ->numeric()
                    ->default(0),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('currency'))
            ->defaultSort('position')
            ->columns([
                Tables\Columns\TextColumn::make('currency.currency_code')
                    ->searchable()
                    ->weight('bold')
                    ->label('Валюта'),
                Tables\Columns\TextInputColumn::make('price_to_buy')
                    ->type('number')
                    ->step('0.01')
                    ->rules(fn (CurrencyRate $record) => ['required', 'numeric', 'gt:0', 'lt:'.$record->price_to_sell])
                    ->afterStateUpdated(fn (CurrencyRate $record) => self::warnIfDeviates($record))
                    ->sortable()
                    ->label('Ціна купівлі'),
                Tables\Columns\TextInputColumn::make('price_to_sell')
                    ->type('number')
                    ->step('0.01')
                    ->rules(fn (CurrencyRate $record) => ['required', 'numeric', 'gt:'.$record->price_to_buy])
                    ->afterStateUpdated(fn (CurrencyRate $record) => self::warnIfDeviates($record))
                    ->sortable()
                    ->label('Ціна продажу'),
                Tables\Columns\TextColumn::make('nbu')
                    ->label('НБУ')
                    ->getStateUsing(fn (CurrencyRate $record) => self::nbuRate($record))
                    ->formatStateUsing(fn ($state) => number_format((float) $state, $state < 1 ? 4 : 2, '.', ' '))
                    ->description(fn (CurrencyRate $record) => self::deviationText($record))
                    ->color(fn (CurrencyRate $record) => self::deviationProblem($record) ? 'danger' : null)
                    ->icon(fn (CurrencyRate $record) => self::deviationProblem($record) ? 'heroicon-m-exclamation-triangle' : null)
                    ->tooltip(fn (CurrencyRate $record) => self::deviationProblem($record))
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Оновлено')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('position')
                    ->label('Позиція')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('shift')
                    ->label('Зсунути курс')
                    ->icon('heroicon-o-arrows-up-down')
                    ->form([
                        Forms\Components\Radio::make('side')
                            ->label('Що змінити')
                            ->options(['both' => 'Купівлю і продаж', 'buy' => 'Тільки купівлю', 'sell' => 'Тільки продаж'])
                            ->default('both')
                            ->required(),
                        Forms\Components\TextInput::make('delta')
                            ->label('На скільки, грн')
                            ->helperText('Від\'ємне значення знижує курс, наприклад -0.05.')
                            ->numeric()
                            ->required(),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $delta = (float) $data['delta'];

                        self::applyRates($records, fn (CurrencyRate $record) => [
                            in_array($data['side'], ['both', 'buy']) ? $record->price_to_buy + $delta : (float) $record->price_to_buy,
                            in_array($data['side'], ['both', 'sell']) ? $record->price_to_sell + $delta : (float) $record->price_to_sell,
                        ]);
                    })
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('fromNbu')
                    ->label('Від НБУ + маржа')
                    ->icon('heroicon-o-building-library')
                    ->form([
                        Forms\Components\TextInput::make('buy_margin')
                            ->label('Купівля: нижче НБУ на, %')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(50)
                            ->default(1)
                            ->required(),
                        Forms\Components\TextInput::make('sell_margin')
                            ->label('Продаж: вище НБУ на, %')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(50)
                            ->default(1)
                            ->required(),
                    ])
                    ->action(function (Collection $records, array $data) {
                        if (! self::nbu()) {
                            Notification::make()->danger()->title('Не вдалося отримати курс НБУ, спробуйте пізніше.')->send();

                            return;
                        }

                        self::applyRates($records, fn (CurrencyRate $record) => ($nbu = self::nbuRate($record)) ? [
                            $nbu * (1 - $data['buy_margin'] / 100),
                            $nbu * (1 + $data['sell_margin'] / 100),
                        ] : null);
                    })
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Застосовує нові курси [купівля, продаж] до записів. Записи без курсу (null)
     * або з некоректним результатом (≤ 0, купівля ≥ продажу) пропускаються.
     *
     * @param  callable(CurrencyRate): (array{float, float}|null)  $calculate
     */
    private static function applyRates(Collection $records, callable $calculate): void
    {
        $updated = [];
        $skipped = [];

        DB::transaction(function () use ($records, $calculate, &$updated, &$skipped) {
            foreach ($records->load('currency') as $record) {
                $code = $record->currency?->currency_code ?? '#'.$record->id;
                [$buy, $sell] = $calculate($record) ?? [null, null];

                // Колонки decimal(10,2), тож округлюємо до копійок, як їх збереже БД.
                $buy = $buy === null ? null : round($buy, 2);
                $sell = $sell === null ? null : round($sell, 2);

                if ($buy === null || $buy <= 0 || $sell <= $buy) {
                    $skipped[] = $code;

                    continue;
                }

                $record->update(['price_to_buy' => $buy, 'price_to_sell' => $sell]);
                $updated[] = $code;
            }
        });

        $notification = Notification::make()
            ->title($updated ? 'Оновлено: '.implode(', ', $updated) : 'Жоден курс не змінено')
            ->body($skipped ? 'Пропущено (немає курсу НБУ або купівля ≥ продажу): '.implode(', ', $skipped) : null);

        ($updated ? ($skipped ? $notification->warning() : $notification->success()) : $notification->danger())->send();
    }

    private static function warnIfDeviates(CurrencyRate $record): void
    {
        if ($problem = self::deviationProblem($record)) {
            Notification::make()->warning()->title($record->currency?->currency_code.': '.$problem)->send();
        }
    }

    /**
     * Опис проблеми з курсом або null, якщо все гаразд.
     */
    private static function deviationProblem(CurrencyRate $record): ?string
    {
        if ($record->price_to_buy >= $record->price_to_sell) {
            return 'Купівля не менша за продаж.';
        }

        $nbu = self::nbuRate($record);

        if (! $nbu) {
            return null;
        }

        $limit = self::NBU_DEVIATION_WARNING;

        foreach (['Купівля' => $record->price_to_buy, 'Продаж' => $record->price_to_sell] as $label => $price) {
            if (abs($price - $nbu) / $nbu * 100 > $limit) {
                return "{$label} відхиляється від НБУ більше ніж на {$limit}%.";
            }
        }

        return null;
    }

    private static function deviationText(CurrencyRate $record): ?string
    {
        $nbu = self::nbuRate($record);

        if (! $nbu) {
            return null;
        }

        $percent = fn ($price) => sprintf('%+.1f%%', ($price - $nbu) / $nbu * 100);

        return $percent($record->price_to_buy).' / '.$percent($record->price_to_sell);
    }

    private static function nbuHint(?CurrencyRate $record): ?string
    {
        $nbu = $record ? self::nbuRate($record) : null;

        return $nbu ? 'Курс НБУ сьогодні: '.$nbu : null;
    }

    private static function nbu(): array
    {
        return self::$nbu ??= app(NbuRates::class)->today();
    }

    private static function nbuRate(CurrencyRate $record): ?float
    {
        return self::nbu()[$record->currency?->currency_code] ?? null;
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCurrencyRates::route('/'),
            'create' => Pages\CreateCurrencyRate::route('/create'),
            'edit' => Pages\EditCurrencyRate::route('/{record}/edit'),
        ];
    }
}
