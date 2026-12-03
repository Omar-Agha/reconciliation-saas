<?php

namespace App\Providers;

use App\Modules\DataSources\Models\DataSource;
use App\Modules\DataSources\Policies\DataSourcePolicy;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Policies\ImportBatchPolicy;
use App\Modules\Ingestion\Policies\MappingTemplatePolicy;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(DataSource::class, DataSourcePolicy::class);
        Gate::policy(ImportBatch::class, ImportBatchPolicy::class);
        Gate::policy(MappingTemplate::class, MappingTemplatePolicy::class);
        URL::useOrigin((string) config('app.url'));
    }
}
