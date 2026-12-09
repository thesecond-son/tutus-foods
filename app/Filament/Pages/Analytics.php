<?php

namespace App\Filament\Pages;

use App\Filament\Analytics\Widgets\BuyingJourneyChart;
use App\Filament\Analytics\Widgets\CategoryRevenueChart;
use App\Filament\Analytics\Widgets\DeliveryPickupChart;
use App\Filament\Analytics\Widgets\KeyPagesChart;
use App\Filament\Analytics\Widgets\MostViewedProductsChart;
use App\Filament\Analytics\Widgets\PaymentMethodChart;
use App\Filament\Analytics\Widgets\SalesOverTimeChart;
use App\Filament\Analytics\Widgets\SalesStatsOverview;
use App\Filament\Analytics\Widgets\SeasonalSalesChart;
use App\Filament\Analytics\Widgets\TopBlogPostsChart;
use App\Filament\Analytics\Widgets\TopProductsByQuantityChart;
use App\Filament\Analytics\Widgets\TopProductsByRevenueChart;
use App\Filament\Analytics\Widgets\VisitorSourcesChart;
use App\Filament\Analytics\Widgets\VisitsOverTimeChart;
use App\Filament\Analytics\Widgets\VisitStatsOverview;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Read-only sales analytics for the bakery owner. Admins only.
 */
class Analytics extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'analytics';

    protected static ?string $title = 'Analytics';

    protected static ?string $navigationLabel = 'Analytics';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = -1;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole('admin');
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->schema([
                    Select::make('range')
                        ->label('Show sales for')
                        ->options([
                            '7' => 'Last 7 days',
                            '30' => 'Last 30 days',
                            '90' => 'Last 90 days',
                            'year' => 'This year so far',
                            '365' => 'Last 12 months',
                            'custom' => 'Choose dates',
                        ])
                        ->default('30')
                        ->selectablePlaceholder(false)
                        ->live(),
                    DatePicker::make('from')
                        ->label('From')
                        ->maxDate(now())
                        ->visible(fn (Get $get) => $get('range') === 'custom'),
                    DatePicker::make('to')
                        ->label('To')
                        ->maxDate(now())
                        ->visible(fn (Get $get) => $get('range') === 'custom'),
                ])
                ->columns(3)
                ->columnSpanFull(),
        ]);
    }

    /** Also registered with Livewire in AdminPanelProvider, so chart refreshes and filter changes can find them. */
    public const WIDGETS = [
        SalesStatsOverview::class,
        SalesOverTimeChart::class,
        TopProductsByRevenueChart::class,
        TopProductsByQuantityChart::class,
        DeliveryPickupChart::class,
        PaymentMethodChart::class,
        SeasonalSalesChart::class,
        CategoryRevenueChart::class,
        VisitStatsOverview::class,
        VisitsOverTimeChart::class,
        BuyingJourneyChart::class,
        VisitorSourcesChart::class,
        KeyPagesChart::class,
        MostViewedProductsChart::class,
        TopBlogPostsChart::class,
    ];

    public function getWidgets(): array
    {
        return self::WIDGETS;
    }

    public function getColumns(): int|array
    {
        return 2;
    }
}
