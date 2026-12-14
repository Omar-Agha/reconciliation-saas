<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\Reconciliation\RunFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$start = hrtime(true);
$prior = isset($argv[1]) ? ReconciliationRun::query()->findOrFail((int) $argv[1]) : null;
if ($prior === null) {
    $fixture = RunFixture::create(stableRight: true);
    Storage::forgetDisk('ingestion');
    $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
        $fixture->actor, $fixture->configurationId, new MatchingPolicy(8, 1),
    ));
    foreach ([[$fixture->left, 'L'], [$fixture->right, 'R']] as [$source, $side]) {
        $csv = '';
        for ($i = 1; $i <= 1000; $i++) {
            $day = $i === 18 ? ($side === 'L' ? 20 : 21) : 17;
            $amount = $i === 16 && $side === 'R' ? 6 : 5;
            $reference = match (true) {
                $i <= 12 => 'hot',
                $i === 17 => 'missing-'.$side,
                default => 'pair-'.$i,
            };
            $csv .= "2026-09-$day,$amount,USD,$side$i,$reference,,,,,,C\n";
        }
        if ($side === 'R') {
            $csv .= "2026-09-17,5,USD,R1001,extra-right,,,,,,C\n";
        }
        $fixture->publish($source->prepare($csv));
    }
    $fixture->publish($fixture->left->prepare("2026-09-17,6,USD,L13,pair-13,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R15,alternate-15,,,,,,C\n"));
    for ($depth = 0; $depth < 8; $depth++) {
        $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R14,pair-14,,audit observation {$depth},,,,C\n"));
    }
    foreach (['financial_transactions', 'normalization_executions', 'transaction_observations', 'import_rows'] as $table) {
        DB::statement('ANALYZE '.$table);
    }
    $actor = $fixture->actor;
    $organization = $fixture->organizationId;
    $configuration = $fixture->configurationId;
} else {
    $actor = User::query()->findOrFail($prior->initiated_by_user_id);
    $organization = $prior->organization_id;
    $configuration = $prior->configuration_id;
}

$request = new RunRequest($configuration, '2026-09-17', '2026-09-20', '2026-09-17', '2026-09-20', 'USD', (string) Str::uuid());
$run = app(TenantContext::class)->runForMember($actor, $organization, fn () => app(AdmitRun::class)->execute($actor, $request));
echo json_encode([
    'run' => $run->id, 'organization' => $organization, 'size' => 1000,
    'shape' => $prior === null ? 'mixed' : 'mixed-repeat',
    'preparation_seconds' => (hrtime(true) - $start) / 1e9,
], JSON_THROW_ON_ERROR).PHP_EOL;
