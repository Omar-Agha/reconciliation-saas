<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

enum RunStage: string
{
    case LoadingInputs = 'loading_inputs';
    case InputsLoaded = 'inputs_loaded';
    case Failed = 'failed';
}
