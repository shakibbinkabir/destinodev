<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Car;
use App\Services\AucnetStockService;
use Illuminate\Http\Request;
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
 *
 * Only our own pages get photos: crawlers and hotlinkers are refused before
 * anything is fetched or cached, so bots can't fill the disk/inode quota or
 * hammer AUCNET (and AUCNET's photos stay out of search indexes). robots.txt
 * and a Cloudflare WAF rule (docs/runbook.md) stop most of them earlier.
 */
class AucnetImageController
{
    public function __invoke(Request $request, string $year, string $no, string $file, AucnetStockService $aucnet): BinaryFileResponse
    {
        abort_unless($this->fromOurSite($request), 403);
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

    /**
     * A browser showing one of our pages: not a self-declared crawler, and
     * either the browser marks the request same-site (Sec-Fetch-Site, which
     * referrer-stripping extensions leave alone) or the Referer is our site.
     * ponytail: a scraper that fakes a browser UA and our Referer still gets
     * through; Cloudflare's bot scoring is the layer for that.
     */
    private function fromOurSite(Request $request): bool
    {
        if (preg_match('/bot|crawl|spider|slurp|scrap|preview|fetch|curl|wget|python|java\/|go-http|httpclient|headless|facebookexternalhit|whatsapp|telegram|^$/i', (string) $request->userAgent())) {
            return false;
        }
        if (in_array($request->header('Sec-Fetch-Site'), ['same-origin', 'same-site'], true)) {
            return true;
        }
        $from = parse_url((string) $request->header('Referer'), PHP_URL_HOST);
        $ours = array_filter([parse_url((string) config('app.frontend_url'), PHP_URL_HOST), parse_url((string) config('app.url'), PHP_URL_HOST)]);

        return is_string($from) && in_array(preg_replace('/^www\./', '', $from), $ours, true);
    }
}
