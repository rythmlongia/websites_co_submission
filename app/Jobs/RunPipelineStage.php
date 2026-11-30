<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Pipeline\Pipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunPipelineStage implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $siteId, public string $stage)
    {
    }

    public function handle(Pipeline $pipeline): void
    {
        $site = Site::find($this->siteId);
        if (! $site) {
            return;
        }

        try {
            match ($this->stage) {
                'ingest' => $pipeline->ingest($site),
                'analyse' => $pipeline->analyse($site),
                'reanalyse' => $pipeline->reanalyse($site),
                'generate' => $pipeline->generate($site),
            };
        } catch (Throwable $e) {
            Log::error('Pipeline stage failed', ['site' => $site->id, 'stage' => $this->stage, 'error' => $e->getMessage()]);
            $site->update([
                'status' => 'error',
                'stage_message' => 'Something went wrong during the "'.$this->stage.'" step: '.mb_substr($e->getMessage(), 0, 300).' Your data is saved — click Retry.',
            ]);
        }
    }
}
