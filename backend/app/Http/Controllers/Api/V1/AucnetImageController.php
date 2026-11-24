<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Car;
use App\Services\AucnetStockService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves AUCNET car photos. AUCNET's image host only answers our server's
 * allowlisted IP, so the browser can't load it directly: on first request we
 * fetch from AUCNET and cache to storage/app/private/aucnet/, then serve from
 * disk with a long immutable cache header (Cloudflare holds it after that).
 *
 * Only images of cars we actually list are proxied, so this can't be used as
 * an open relay into AUCNET's inventory.
 */
class AucnetImageController
{
    public function __invoke(string $year, string $no, string $file, AucnetStockService $aucnet): BinaryFileResponse
    {
        abort_unless(Car::where('external_id', AucnetStockService::externalId($year, $no))->exists(), 404);

        $disk = Storage::disk('local');
        $path = "aucnet/{$year}/{$no}/{$file}";

        if (! $disk->exists($path)) {
            $bytes = $aucnet->fetchImage($year, $no, $file);
            abort_if($bytes === null, 404);
            $disk->put($path, $bytes);
        }

        return response()->file($disk->path($path), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
    }
}
