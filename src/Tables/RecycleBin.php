<?php

namespace Promethys\Revive\Tables;

use App\Models\User;
use Carbon\Carbon;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Promethys\Revive\Models\RecycleBinItem;
use Promethys\Revive\RevivePlugin;

class RecycleBin extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /**
     * User to scope the recycle bin to
     * If null, uses the current authenticated user
     */
    #[Locked]
    public $user = null;

    /**
     * Tenant to scope the recycle bin to
     * If null, uses the current tenant (if multi-tenancy is enabled)
     */
    #[Locked]
    public $tenant = null;

    /**
     * Specific models to include in the recycle bin
     * If null, includes all Recyclable models
     */
    #[Locked]
    public array $models = [];

    /**
     * Whether to show all records (admin mode) or scope to user/tenant
     */
    #[Locked]
    public bool $showAllRecords = false;

    /**
     * Whether to enable user-based filtering
     */
    #[Locked]
    public bool $enableUserScoping = true;

    /**
     * Whether to enable tenant-based filtering
     */
    #[Locked]
    public bool $enableTenantScoping = true;

    public function boot(): void
    {
        try {
            $plugin = RevivePlugin::get();
        } catch (\Throwable $e) {
            $plugin = null;
        }

        abort_if($plugin && ! $plugin->isAuthorized(), 403);
    }

    public function mount(
        $user = null,
        $tenant = null,
        array $models = [],
        bool $showAllRecords = false,
        bool $enableUserScoping = true,
        bool $enableTenantScoping = true
    ): void {
        $this->user = $user;
        $this->tenant = $tenant;
        $this->models = $models;
        $this->showAllRecords = $showAllRecords;
        $this->enableUserScoping = $enableUserScoping;
        $this->enableTenantScoping = $enableTenantScoping;

        // Auto-detect current user and tenant if not provided
        if (! $this->showAllRecords) {
            if ($this->user === null && $this->enableUserScoping) {
                $this->user = Auth::user();
            }

            if ($this->tenant === null && $this->enableTenantScoping) {
                // Try to get current Filament tenant
                if (function_exists('filament') && filament()->getTenant()) {
                    $this->tenant = filament()->getTenant();
                }
            }
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getQuery())
            ->emptyStateIcon('heroicon-o-archive-box')
            ->emptyStateHeading(__('revive::translations.tables.empty_state.title'))
            ->emptyStateDescription(__('revive::translations.tables.empty_state.description'))
            ->defaultSort('deleted_at', 'desc')
            ->recordAction('view_details')
            ->columns($this->getTableColumns())
            ->filters($this->getTableFilters())
            ->headerActions($this->getTableHeaderActions())
            ->recordActions($this->getTableRecordActions())
            ->toolbarActions($this->getTableToolbarActions());
    }

    protected function getQuery(): Builder
    {
        $query = RecycleBinItem::query();

        // Apply model filtering
        if (! empty($this->models)) {
            $query->whereIn('model_type', $this->models);
        }

        // Apply user scoping
        if (! $this->showAllRecords && $this->enableUserScoping) {
            if ($this->user) {
                $userId = is_object($this->user) ? $this->user->getKey() : $this->user;
                $query->where('deleted_by', $userId);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // Apply tenant scoping
        if (! $this->showAllRecords && $this->enableTenantScoping && $this->tenant) {
            $tenantId = is_object($this->tenant) ? $this->tenant->getKey() : $this->tenant;
            $query->where('tenant_id', $tenantId);
        } elseif (! $this->showAllRecords && $this->enableTenantScoping && function_exists('filament') && filament()->getCurrentPanel()?->hasTenancy()) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    protected function getTableColumns(): array
    {
        return [
            TextColumn::make('model_id')
                ->label(__('revive::translations.tables.columns.model_id'))
                ->sortable()
                ->searchable(),

            TextColumn::make('model_type')
                ->label(__('revive::translations.tables.columns.model_type'))
                ->badge()
                ->sortable()
                ->searchable(),

            TextColumn::make('deleted_by')
                ->label(__('revive::translations.tables.columns.deleted_by'))
                ->getStateUsing(function (RecycleBinItem $record) {
                    /** @phpstan-ignore property.notFound (Eloquent false positive) */
                    if (! $record->deleted_by) {
                        return null;
                    }

                    // Try to get user name
                    /** @phpstan-ignore class.notFound (Default Laravel User model namespace) */
                    $userModel = config('auth.providers.users.model', User::class);
                    if (class_exists($userModel)) {
                        $user = $userModel::find($record->deleted_by);

                        return $user ? ($user->name ?? $user->email ?? "User #{$user->id}") : "User #{$record->deleted_by}";
                    }

                    return "User #{$record->deleted_by}";
                })
                ->placeholder('N/A')
                ->visible(fn () => $this->showAllRecords || ! $this->enableUserScoping),

            TextColumn::make('deleted_at')
                ->label(__('revive::translations.tables.columns.deleted_at'))
                ->dateTime()
                ->tooltip(function ($state) {
                    $date = new Carbon($state);

                    return $date
                        ->locale(App::getLocale())
                        ->diffForHumans();
                })
                ->sortable(),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            SelectFilter::make('model_type')
                ->label(__('revive::translations.tables.columns.model_type'))
                ->options($this->getModelTypeOptions())
                ->searchable()
                ->multiple(),
        ];
    }

    protected function getTableHeaderActions(): array
    {
        return [
            //
        ];
    }

    protected function getTableRecordActions(): array
    {
        return [
            ViewAction::make('view_details')
                ->button()
                ->modalHeading(__('revive::translations.tables.actions.view_details.modal_heading'))
                ->schema(fn ($record) => $this->buildStateSchema(
                    $this->normalizeState($record->state),
                    $this->formatLabel(class_basename($record->model_type))
                ))
                ->slideOver(),
            RestoreAction::make('restore')
                ->button()
                ->visible(true)
                ->modalHeading(__('revive::translations.tables.actions.restore.modal_heading'))
                ->modalDescription(__('revive::translations.tables.actions.restore.modal_description'))
                ->action(function ($record) {
                    try {
                        $isRestored = $this->restoreModel($record);

                        if ($isRestored === true) {
                            return $isRestored;
                        } else {
                            throw new \Exception;
                        }
                    } catch (\Throwable $th) {
                        Log::error('Unable to restore model.', [
                            'message' => $th->getMessage(),
                            'file' => $th->getFile(),
                            'line' => $th->getLine(),
                            'trace' => $th->getTrace(),
                        ]);

                        return false;
                    }
                })
                ->successNotification(Notification::make()
                    ->success()
                    ->title(__('revive::translations.tables.actions.restore.success_notification_title')))
                ->failureNotification(Notification::make()
                    ->danger()
                    ->title(__('revive::translations.tables.actions.restore.failure_notification_title'))),
            ForceDeleteAction::make('force_delete')
                ->button()
                ->visible(true)
                ->modalHeading(__('revive::translations.tables.actions.force_delete.modal_heading'))
                ->modalDescription(__('revive::translations.tables.actions.force_delete.modal_description'))
                ->action(function ($record) {
                    try {
                        $isDeleted = $this->forceDeleteModel($record);

                        if ($isDeleted === true) {
                            return $isDeleted;
                        } else {
                            throw new \Exception;
                        }
                    } catch (\Throwable $th) {
                        Log::error('Unable to permanently delete model.', [
                            'message' => $th->getMessage(),
                            'file' => $th->getFile(),
                            'line' => $th->getLine(),
                            'trace' => $th->getTrace(),
                        ]);

                        return false;
                    }
                })
                ->successNotification(Notification::make()
                    ->success()
                    ->title(__('revive::translations.tables.actions.force_delete.success_notification_title')))
                ->failureNotification(Notification::make()
                    ->danger()
                    ->title(__('revive::translations.tables.actions.force_delete.failure_notification_title'))),
        ];
    }

    protected function getTableToolbarActions(): array
    {
        return [
            RestoreBulkAction::make('restore_selected')
                ->button()
                ->action(function (Collection $models) {
                    $total = $models->count();
                    $success = 0;

                    foreach ($models as $model) {
                        try {
                            if ($this->restoreModel($model)) {
                                $success++;
                            }
                        } catch (\Throwable $th) {
                            /** @phpstan-ignore property.notFound,property.notFound (Eloquent false positive) */
                            Log::error("Restore failed for {$model->model_type}#{$model->model_id}: {$th->getMessage()}");
                        }
                    }

                    $this->sendBulkNotification('restore', $success, $total);
                })
                ->deselectRecordsAfterCompletion(),
            ForceDeleteBulkAction::make('force_delete_selected')
                ->button()
                ->action(function (Collection $models) {
                    $total = $models->count();
                    $success = 0;

                    foreach ($models as $model) {
                        try {
                            if ($this->forceDeleteModel($model)) {
                                $success++;
                            }
                        } catch (\Throwable $th) {
                            /** @phpstan-ignore property.notFound,property.notFound (Eloquent false positive) */
                            Log::error("Force delete failed for {$model->model_type}#{$model->model_id}: {$th->getMessage()}");
                        }
                    }

                    $this->sendBulkNotification('force_delete', $success, $total);
                })
                ->deselectRecordsAfterCompletion(),
        ];
    }

    protected function getModelTypeOptions(): array
    {
        $query = $this->getQuery();

        return $query
            ->select('model_type')
            ->distinct()
            ->pluck('model_type', 'model_type')
            ->toArray();
    }

    protected function sendBulkNotification(string $action, int $success, int $total): void
    {
        if ($success === $total) {
            // FIXME: temporarly disable custom success notification. Use the default Filament one
            // Notification::make()
            //     ->title(trans_choice('revive::translations.tables.bulk_actions.' . $action . '.success_notification_title', $total, ['count' => $total]))
            //     ->body(trans_choice('revive::translations.tables.bulk_actions.' . $action . '.success_notification_body', $total, ['count' => $total]))
            //     ->success()
            //     ->send();
        } elseif ($success > 0) {
            Notification::make()
                ->title(__('revive::translations.tables.bulk_actions.' . $action . '.warning_notification_title'))
                ->body(__('revive::translations.tables.bulk_actions.' . $action . '.warning_notification_body', [
                    'success' => $success,
                    'total' => $total,
                    'failed' => $total - $success,
                ]))
                ->warning()
                ->send();
        } else {
            Notification::make()
                ->title(__('revive::translations.tables.bulk_actions.' . $action . '.failure_notification_title'))
                ->body(trans_choice('revive::translations.tables.bulk_actions.' . $action . '.failure_notification_body', $total, ['count' => $total]))
                ->danger()
                ->send();
        }
    }

    protected function restoreModel($record)
    {
        return $record->model?->restore();
    }

    protected function forceDeleteModel($record)
    {
        return $record->model?->forceDelete();
    }

    protected function normalizeState(mixed $state): array
    {
        if (is_string($state)) {
            $decoded = json_decode($state, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }

            return ['value' => $state];
        }

        if (is_array($state)) {
            return $state;
        }

        if (is_object($state)) {
            return (array) $state;
        }

        return ['value' => $state];
    }

    private function buildStateSchema(array $data, string $label): array
    {
        [$scalars, $nested] = $this->splitScalarAndNested($data);

        $components = [];

        if ($scalars !== []) {
            $components[] = KeyValueEntry::make('state_' . Str::slug($label))
                ->label($label)
                ->getStateUsing(fn () => $scalars);
        }

        foreach ($nested as $key => $value) {
            $nestedLabel = $this->formatLabel($key);

            if ($this->isListArray($value)) {
                $itemSections = [];
                foreach ($value as $i => $item) {
                    $itemArray = is_array($item) ? $item : (is_object($item) ? (array) $item : ['value' => $item]);
                    $itemSections[] = Section::make("#{$i}")
                        ->schema($this->buildStateSchema($itemArray, $nestedLabel))
                        ->collapsed();
                }

                $components[] = Section::make($nestedLabel)
                    ->schema($itemSections)
                    ->collapsed();

                continue;
            }

            $valueArray = is_array($value) ? $value : (array) $value;

            $components[] = Section::make($nestedLabel)
                ->schema($this->buildStateSchema($valueArray, $nestedLabel))
                ->collapsed();
        }

        return $components;
    }

    private function splitScalarAndNested(array $data): array
    {
        $scalars = [];
        $nested = [];

        foreach ($data as $key => $value) {
            $k = is_int($key) ? "#{$key}" : $key;

            if (is_null($value)) {
                $scalars[$k] = '—';

                continue;
            }

            if (is_bool($value)) {
                $scalars[$k] = $value ? __('Yes') : __('No');

                continue;
            }

            if (is_scalar($value)) {
                $scalars[$k] = (string) $value;

                continue;
            }

            if (is_object($value)) {
                $value = (array) $value;
            }

            if (is_array($value)) {
                if ($value === []) {
                    $scalars[$k] = '—';
                } else {
                    $nested[$k] = $value;
                }

                continue;
            }

            // unknown type
            $scalars[$k] = '-';
        }

        return [$scalars, $nested];
    }

    private function isListArray(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    private function formatLabel(mixed $value): string
    {
        return __(Str::of((string) $value)->headline()->lower()->ucfirst()->toString());
    }

    public function render()
    {
        return view('revive::tables.recycle-bin');
    }
}
