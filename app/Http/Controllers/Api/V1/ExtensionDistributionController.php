<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Plugin\Distribution\ExtensionDistribution;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Public extension distribution API (off unless WENTO_MARKETPLACE_DISTRIBUTE=true):
 *   GET /api/v1/extensions/catalog            newest version of every extension, free or paid
 *   GET /api/v1/extensions/versions           { versions: { "vendor/name": "1.2.0" } }
 *   GET /api/v1/extensions/{vendor}/{name}/download   the zip (free extensions only)
 */
class ExtensionDistributionController extends Controller
{
    public function __construct(protected ExtensionDistribution $distribution) {}

    public function catalog(Request $request): JsonResponse
    {
        $this->assertOn();
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $items = array_map(fn (array $row) => $this->publicRow($row), $this->distribution->catalog());
        if ($q !== '') {
            $items = array_values(array_filter($items, fn (array $row) => str_contains(mb_strtolower($row['id'].' '.$row['display_name'].' '.$row['sku']), mb_substr($q, 0, 100))));
        }

        return response()->json(['items' => $items, 'count' => count($items)])
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function versions(): JsonResponse
    {
        $this->assertOn();
        $versions = [];
        foreach ($this->distribution->catalog() as $row) {
            $versions[$row['id']] = $row['version'];
        }

        return response()->json(['versions' => $versions])->header('Cache-Control', 'public, max-age=300');
    }

    public function download(string $vendor, string $name): BinaryFileResponse|JsonResponse
    {
        $this->assertOn();
        $entry = $this->distribution->find($vendor, $name);
        if ($entry === null) {
            return response()->json(['message' => 'Extension not found.'], 404);
        }
        if (empty($entry['free'])) {
            return response()->json([
                'message' => 'This extension is paid. Buy it on the marketplace, then upload the zip in Extensions.',
                'product_url' => $entry['product_url'],
            ], 402);
        }
        $zip = $this->distribution->zipFor($entry);
        if ($zip === null) {
            return response()->json(['message' => 'The extension file is not available right now.'], 404);
        }

        $response = response()->download($zip['path'], $entry['vendor'].'-'.$entry['name'].'-'.$entry['version'].'.zip', [
            'Content-Type' => 'application/zip',
            'X-Content-SHA256' => (string) $entry['sha256'],
            'X-Extension-Version' => (string) $entry['version'],
            'Cache-Control' => 'no-store',
        ]);
        if ($zip['temporary']) {
            $response->deleteFileAfterSend(true);
        }

        return $response;
    }

    protected function assertOn(): void
    {
        if (! ExtensionDistribution::enabled()) {
            abort(404);
        }
    }

    /** @param  array<string, mixed>  $row */
    protected function publicRow(array $row): array
    {
        unset($row['attachment_id']);

        return $row;
    }
}
