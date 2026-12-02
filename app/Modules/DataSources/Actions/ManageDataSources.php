<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class ManageDataSources
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): DataSource
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $input): DataSource {
            $values = $this->settings($input);
            $this->ensureAvailableName($organization, $values['name']);

            $source = new DataSource($values);
            $source->organization()->associate($organization);
            $source->save();
            $this->audit->execute(AuditAction::DataSourceCreated, $source, $actor, $organization);

            return $source->refresh();
        });
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, int $sourceId, array $input): DataSource
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $sourceId, $input): DataSource {
            $source = $this->lockedSource($organization, $sourceId);

            if (! $source->isActive()) {
                throw ValidationException::withMessages(['name' => __('Restore this data source before editing its settings.')]);
            }

            $values = $this->settings($input);
            $this->ensureAvailableName($organization, $values['name'], $source);
            $source->fill($values);

            if ($source->isDirty()) {
                $changedFields = implode(',', array_keys($source->getDirty()));
                $source->save();
                $this->audit->execute(AuditAction::DataSourceUpdated, $source, $actor, $organization, ['changed_fields' => $changedFields]);
            }

            return $source->refresh();
        });
    }

    public function archive(User $actor, int $sourceId): DataSource
    {
        return $this->changeArchiveState($actor, $sourceId, archive: true);
    }

    public function restore(User $actor, int $sourceId): DataSource
    {
        return $this->changeArchiveState($actor, $sourceId, archive: false);
    }

    private function changeArchiveState(User $actor, int $sourceId, bool $archive): DataSource
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $sourceId, $archive): DataSource {
            $source = $this->lockedSource($organization, $sourceId);

            if ($source->isActive() !== $archive) {
                return $source;
            }

            if ($archive) {
                $source->archive($actor);
            } else {
                $source->restore();
            }

            $source->save();
            $this->audit->execute($archive ? AuditAction::DataSourceArchived : AuditAction::DataSourceRestored, $source, $actor, $organization);

            return $source->refresh();
        });
    }

    private function lockedSource(Organization $organization, int $sourceId): DataSource
    {
        return DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($sourceId);
    }

    private function ensureAvailableName(Organization $organization, string $name, ?DataSource $except = null): void
    {
        $existing = DataSource::query()
            ->where('organization_id', $organization->id)
            ->whereRaw('name_key = lower(?)', [$name]);

        if ($except !== null) {
            $existing->whereKeyNot($except->id);
        }

        if ($existing->exists()) {
            throw ValidationException::withMessages(['name' => __('A data source with this name already exists in this organization.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, classification: string, account_label?: string|null, default_currency?: string|null, timezone?: string|null}
     */
    private function settings(array $input): array
    {
        foreach (['name', 'account_label', 'default_currency', 'timezone'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $value = trim($input[$field]);
                $input[$field] = $value === '' ? null : $value;
            }
        }

        if (is_string($input['default_currency'] ?? null)) {
            $input['default_currency'] = strtoupper($input['default_currency']);
        }

        return Validator::make($input, [
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'classification' => ['required', 'string', Rule::enum(DataSourceClassification::class)],
            'account_label' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'default_currency' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'timezone' => ['nullable', 'string', 'max:64', 'timezone'],
        ], [
            'default_currency.regex' => __('Enter a three-letter currency code, such as USD.'),
            'timezone.timezone' => __('Enter a valid IANA timezone, such as Europe/London.'),
        ])->validate();
    }
}
