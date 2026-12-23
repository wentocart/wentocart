<?php

namespace Modules\Weblytic\Wtspaypal\Http;

use App\Domain\Plugin\Support\ModuleController;
use App\Domain\Plugin\Support\ModuleRequest;
use Modules\Weblytic\Wtspaypal\Support\PaypalLog;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadLogController extends ModuleController
{
    public function index(ModuleRequest $request): array
    {
        return ['title' => 'Download Log', 'blocks' => []];
    }

    public function download(ModuleRequest $request): BinaryFileResponse
    {
        $path = PaypalLog::ensureFile($this->ctx->manifest());

        return response()->download($path, 'error_log.txt', [
            'Content-Type' => 'text/plain',
        ]);
    }
}
