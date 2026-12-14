<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\IngestionDisplay;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Policy\DirectionPair;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\ConfigurationDetails;
use App\Modules\Reconciliation\Queries\Configurations;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final class Forms
{
    public static function source(bool $left): Select
    {
        $field = $left ? 'left_source' : 'right_source';
        $other = $left ? 'right_source' : 'left_source';

        return Select::make($field)->label(fn (Get $get): string => ($purpose = self::purpose($get)) === null
            ? __('reconciliation.'.$field) : ($left ? $purpose->leftRole() : $purpose->rightRole())->label())
            ->required()->searchable()->live()->disabled(fn (Get $get): bool => self::purpose($get) === null)
            ->getSearchResultsUsing(fn (Get $get, string $search): array => app(CustomerAccess::class)->run(
                function (User $actor) use ($get, $left, $other, $search): array {
                    $purpose = self::purpose($get);
                    if ($purpose === null) {
                        return [];
                    }

                    return app(CustomerReconciliation::class)->sources($actor, $left ? $purpose->leftRole() : $purpose->rightRole())
                        ->when(TransactionDisplay::filterId($get($other)), fn ($query, int $id) => $query->where('id', '<>', $id))
                        ->where('name', 'ilike', CustomerReconciliation::namePattern($search))->orderBy('name')->orderBy('id')->limit(25)
                        ->pluck('name', 'id')->all();
                },
            ))
            ->getOptionLabelUsing(fn (Get $get, mixed $value): ?string => app(CustomerAccess::class)->run(
                function (User $actor) use ($get, $left, $value): ?string {
                    $purpose = self::purpose($get);
                    $id = TransactionDisplay::filterId($value);
                    if ($purpose === null || $id === null) {
                        return null;
                    }

                    $source = app(CustomerReconciliation::class)->sources($actor, $left ? $purpose->leftRole() : $purpose->rightRole())->find($id);

                    return $source instanceof DataSource ? $source->name : null;
                },
            ));
    }

    public static function configuration(bool $active = false): Select
    {
        $select = Select::make('configuration_id')->label(__('reconciliation.configuration'))->required()->searchable()
            ->getSearchResultsUsing(fn (string $search): array => self::configurationOptions($active, $search))
            ->getOptionLabelUsing(fn (mixed $value): ?string => app(CustomerAccess::class)->run(
                function (User $actor) use ($value, $active): ?string {
                    $query = app(CustomerReconciliation::class);
                    $configuration = ($active ? $query->admissionConfigurations($actor) : $query->configurations($actor))
                        ->find(TransactionDisplay::filterId($value) ?? 0);

                    return $configuration === null ? null : self::configurationLabel($configuration, $active);
                },
            ));

        return $active ? $select->options(fn (): array => self::configurationOptions(true))->preload() : $select;
    }

    /** @return array<int,string> */
    private static function configurationOptions(bool $active, string $search = ''): array
    {
        return app(CustomerAccess::class)->run(function (User $actor) use ($active, $search): array {
            $query = app(CustomerReconciliation::class);

            return ($active ? $query->admissionConfigurations($actor) : $query->configurations($actor)->withoutEagerLoads())
                ->when($search !== '', fn ($query) => $query->where('name', 'ilike', CustomerReconciliation::namePattern($search)))
                ->orderBy('name')->orderBy('id')->limit(25)->get()
                ->mapWithKeys(fn (Configuration $configuration): array => [$configuration->id => self::configurationLabel($configuration, $active)])->all();
        });
    }

    private static function configurationLabel(Configuration $configuration, bool $active): string
    {
        return $active ? __('reconciliation.configuration_source_pair', [
            'name' => $configuration->name, 'left' => $configuration->leftSource?->name, 'right' => $configuration->rightSource?->name,
        ]) : $configuration->name;
    }

    /** @return list<Component> */
    public static function policy(ConfigurationDetails $configuration): array
    {
        $directionOptions = [];
        foreach (DirectionPair::cases() as $pair) {
            [$left, $right] = explode('_', $pair->value);
            $directionOptions[$pair->value] = __('reconciliation.oriented_direction', [
                'left' => $configuration->left['name'], 'left_direction' => IngestionDisplay::direction($left),
                'right' => $configuration->right['name'], 'right_direction' => IngestionDisplay::direction($right),
            ]);
        }

        return [
            Section::make(__('reconciliation.policy_fixed_heading'))->columns(2)->compact()->schema([
                Text::make(__('reconciliation.policy_fixed_reference')),
                Text::make(__('reconciliation.policy_fixed_amount')),
                Text::make(__('reconciliation.policy_fixed_cardinality')),
                Text::make(__('reconciliation.policy_fixed_currency')),
            ]),
            CheckboxList::make('direction_pairs')->label(__('reconciliation.directions'))->options($directionOptions)->required()
                ->helperText(__('reconciliation.oriented_direction_help', [
                    'left' => $configuration->left['name'], 'left_role' => $configuration->left['role']->label(),
                    'right' => $configuration->right['name'], 'right_role' => $configuration->right['role']->label(),
                ])),
            Select::make('max_forward_days')->label(__('reconciliation.delay_label'))->options([
                0 => __('reconciliation.same_day'),
                1 => __('reconciliation.days', ['count' => 1]),
                2 => __('reconciliation.days', ['count' => 2]),
                3 => __('reconciliation.days', ['count' => 3]),
            ])->required()->default(0)->live()->helperText(function (Get $get) use ($configuration): string {
                $monday = now()->startOfWeek();
                $delay = min(3, max(0, (int) $get('max_forward_days')));

                if ($delay === 0) {
                    return __('reconciliation.same_day_explanation');
                }

                return __('reconciliation.delay_example', ['left' => $configuration->left['name'], 'right' => $configuration->right['name'],
                    'from' => $monday->translatedFormat('l'), 'through' => $monday->copy()->addDays($delay)->translatedFormat('l')]);
            }),
        ];
    }

    /** @return list<Component> */
    public static function admission(?ConfigurationDetails $configuration): array
    {
        $codes = app(CurrencyCatalog::class)->supportedCodes();
        $loaded = [];
        $selected = static function (Get $get) use ($configuration, &$loaded): ?ConfigurationDetails {
            if ($configuration !== null) {
                return $configuration;
            }
            $id = TransactionDisplay::filterId($get('configuration_id'));
            if ($id === null) {
                return null;
            }
            if (! array_key_exists($id, $loaded)) {
                try {
                    $loaded[$id] = app(CustomerAccess::class)->run(fn (User $actor): ConfigurationDetails => app(Configurations::class)->find($actor, $id));
                } catch (ModelNotFoundException) {
                    $loaded[$id] = null;
                }
            }

            return $loaded[$id];
        };

        return [
            ...($configuration === null ? [self::configuration(active: true)->live()] : []),
            Text::make(function (Get $get) use ($selected): string {
                $configuration = $selected($get);

                return $configuration?->activePolicy === null ? __('reconciliation.select_policy_configuration')
                    : __('reconciliation.admission_policy', [
                        'left' => $configuration->left['name'], 'right' => $configuration->right['name'],
                        'version' => $configuration->activePolicy->number, 'days' => $configuration->activePolicy->policy->maxForwardDays,
                        'directions' => implode(', ', array_map(
                            fn (string $pair): string => __('reconciliation.direction.'.$pair), Display::directions($configuration->activePolicy->policy),
                        )),
                    ]);
            }),
            Hidden::make('request_uuid')->default(fn (): string => (string) Str::uuid())->rules(['required', 'uuid']),
            Select::make('period_preset')->label(__('reconciliation.period'))->options([
                'last_week' => __('reconciliation.period_last_week'),
                'month_to_date' => __('reconciliation.period_month_to_date'),
                'previous_month' => __('reconciliation.period_previous_month'),
                'custom' => __('reconciliation.period_custom'),
            ])->default('month_to_date')->dehydrated(false)->live()->afterStateUpdated(function (Set $set, ?string $state): void {
                if ($state === null || $state === 'custom') {
                    return;
                }
                [$from, $through] = self::preset($state);
                $set('left_from', $from);
                $set('left_through', $through);
                $set('right_from', $from);
                $set('right_through', $through);
            }),
            self::periodFields('left', $selected),
            Toggle::make('independent')->label(__('reconciliation.independent_periods'))->live()
                ->helperText(__('reconciliation.shared_period_default'))
                ->afterStateUpdated(function (Get $get, Set $set, bool $state): void {
                    if ($state && blank($get('right_from')) && blank($get('right_through'))) {
                        $set('right_from', $get('left_from'));
                        $set('right_through', $get('left_through'));
                    }
                }),
            self::periodFields('right', $selected)->visible(fn (Get $get): bool => (bool) $get('independent')),
            Select::make('currency_code')->label(__('reconciliation.currency'))->searchable()->preload()->options(array_combine($codes, $codes))
                ->placeholder(__('reconciliation.all_currencies'))
                ->helperText(__('reconciliation.currency_optional')),
            Section::make(__('reconciliation.before_start'))->compact()->collapsible()->collapsed()->schema([
                Text::make(__('reconciliation.admission_help')),
            ]),
        ];
    }

    private static function periodFields(string $side, Closure $selected): Group
    {
        $dateField = static fn (string $end, string $label): DatePicker => DatePicker::make($side.'_'.$end)->label(
            static fn (Get $get): string => __($label, ['source' => $selected($get)?->{$side}['name'] ?? __('reconciliation.'.$side.'_source')]),
        )->required()->live()->afterStateUpdated(static fn (Set $set) => $set('period_preset', 'custom'));

        $start = $dateField('from', 'reconciliation.source_period_start');
        $through = $dateField('through', 'reconciliation.source_period_end')->helperText(static function (Get $get) use ($side): ?string {
            $from = (string) $get($side.'_from');
            $through = (string) $get($side.'_through');
            if ($from === '' || $through === '') {
                return __('reconciliation.period_required');
            }

            return RunRequest::validRange($from, $through) ? null : __('Choose a valid inclusive date range of up to 366 calendar days.');
        });

        if ($side === 'left') {
            $start->default(fn (): string => self::preset('month_to_date')[0]);
            $through->default(fn (): string => self::preset('month_to_date')[1]);
        }

        return Group::make([$start, $through])->columns(2);
    }

    /** @return array{string,string} */
    private static function preset(string $preset): array
    {
        $today = now();
        $previousMonth = $today->copy()->startOfMonth()->subDay();

        return match ($preset) {
            'last_week' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'previous_month' => [$previousMonth->copy()->startOfMonth()->toDateString(), $previousMonth->toDateString()],
            default => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
        };
    }

    private static function purpose(Get $get): ?ReconciliationPurpose
    {
        $value = $get('purpose');

        return is_string($value) ? ReconciliationPurpose::tryFrom($value) : null;
    }
}
