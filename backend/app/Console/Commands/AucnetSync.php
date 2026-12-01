<?php

namespace App\Console\Commands;

use App\Models\Car;
use App\Models\CarImage;
use App\Services\AucnetStockService;
use App\Services\ExchangeRateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Reconcile the catalog against AUCNET's full inventory snapshot.
 *
 * Per the AUCNET spec ("Notes" No.4): the file lists every car, so
 *   - not in DB            → create
 *   - in DB, UPDATED_DATE changed → update (and rebuild its image list)
 *   - in DB, unchanged     → skip
 *   - in DB, not in file   → mark sold (we keep the row, like stock:sync)
 * AUCNET rows are told apart from One-Price rows by the `aucnet-` external_id
 * prefix; each sync only ever marks its own rows sold.
 *
 * The whole file is parsed before anything is marked sold, so a truncated
 * or malformed download aborts without hiding the catalog.
 *
 *   --file=path   read a local aucnet_data.json(.zip) instead of SFTP
 *   --dry-run     parse + count, write nothing
 *   --force       ignore UPDATED_DATE and rewrite every row
 *
 * Prices: the customer yen (AUCNET price + AUCNET_PRICE_MARKUP_JPY) is kept
 * exact in `source_price_jpy`; the API converts it at the live rate, so the
 * site shows that yen regardless of rate moves. `price_jpy` (USD, used only
 * for SQL filters/sorting) is refreshed when the rate moves it >1%, and both
 * are rewritten when the yen itself changes (e.g. a new markup).
 */
class AucnetSync extends Command
{
    protected $signature = 'aucnet:sync
        {--file= : Read this local JSON file instead of downloading over SFTP}
        {--dry-run : Parse and report without writing}
        {--force : Rewrite every row even if UPDATED_DATE is unchanged (after a mapping change)}';

    protected $description = 'Pull the AUCNET inventory snapshot and reconcile the local cars/car_images catalog.';

    public function handle(AucnetStockService $aucnet, ExchangeRateService $fx): int
    {
        $path = $this->option('file');
        if ($path === null) {
            if (! $aucnet->isConfigured()) {
                Log::warning('aucnet:sync skipped — AUCNET SFTP not configured.');
                $this->warn('AUCNET SFTP not configured — set AUCNET_SFTP_HOST etc. in .env.');

                return self::SUCCESS;
            }
            try {
                $path = $aucnet->download();
            } catch (Throwable $e) {
                Log::error('aucnet:sync download failed.', ['reason' => $e->getMessage()]);
                $this->error('Download failed: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        try {
            $rate = (float) $fx->getUsdJpy()['rate'];
        } catch (RuntimeException $e) {
            $this->error('No USD/JPY rate available, cannot price AUCNET cars: '.$e->getMessage());

            return self::FAILURE;
        }

        // AUCNET_MAKERS takes MAKER_CD codes or English names ("TOYOTA" also catches
        // code 910, AUCNET's second Toyota code).
        $makers = array_filter(array_map(fn ($m) => strtoupper(trim($m)), explode(',', (string) config('services.aucnet.makers', ''))));
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $stats = ['rows' => 0, 'skipped' => 0, 'unchanged' => 0, 'repriced' => 0, 'created' => 0, 'updated' => 0, 'marked_sold' => 0, 'errors' => 0];

        // One light query instead of one per row; a snapshot can be tens of thousands of cars.
        $existing = DB::table('cars')
            ->where('external_id', 'like', AucnetStockService::EXTERNAL_ID_PREFIX.'%')
            ->get(['id', 'external_id', 'price_jpy', 'source_price_jpy', 'source_updated_at', 'status', 'deleted_at'])
            ->keyBy('external_id');
        $seen = [];

        try {
            foreach ($aucnet->records($path) as $row) {
                $stats['rows']++;

                if ($makers !== []
                    && ! in_array(trim((string) ($row['MAKER_CD'] ?? '')), $makers, true)
                    && ! in_array(strtoupper(trim((string) ($row['MAKER_EN'] ?? ''))), $makers, true)) {
                    $stats['skipped']++;

                    continue;
                }
                $item = $aucnet->normalize($row, $rate);
                if ($item === null) {
                    $stats['skipped']++;

                    continue;
                }

                $externalId = $item['car']['external_id'];
                $seen[$externalId] = true;
                $current = $existing->get($externalId);

                if (! $force
                    && $current !== null
                    && $current->deleted_at === null
                    && $current->status !== 'sold'
                    && $current->source_updated_at === $item['car']['source_updated_at']) {
                    $price = $item['car']['price_jpy'];
                    $yen = $item['car']['source_price_jpy'];
                    if ((int) $current->source_price_jpy !== $yen || abs($price - (float) $current->price_jpy) > 0.01 * $price) {
                        if (! $dryRun) {
                            Car::whereKey($current->id)->update(['price_jpy' => $price, 'source_price_jpy' => $yen]);
                        }
                        $stats['repriced']++;
                    } else {
                        $stats['unchanged']++;
                    }

                    continue;
                }

                if ($dryRun) {
                    $stats[$current === null ? 'created' : 'updated']++;

                    continue;
                }

                try {
                    $this->upsert($item, $current?->status === 'hidden');
                    $stats[$current === null ? 'created' : 'updated']++;
                } catch (Throwable $e) {
                    $stats['errors']++;
                    Log::warning('aucnet:sync item failed.', ['external_id' => $externalId, 'reason' => $e->getMessage()]);
                }
            }
        } catch (Throwable $e) {
            // Malformed / truncated JSON. Rows written so far are fine; just don't mark anything sold.
            Log::error('aucnet:sync could not parse the snapshot — sold-marking skipped.', ['reason' => $e->getMessage()]);
            $this->error('Snapshot parse failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($stats['rows'] === 0) {
            Log::warning('aucnet:sync snapshot had zero rows — treating as upstream blip.');
            $this->warn('Snapshot contained no cars. Aborting without changes.');

            return self::FAILURE;
        }

        // Only available cars become sold: an admin-hidden car stays hidden
        // (marking it sold would make its page public again).
        $gone = $existing
            ->filter(fn ($car) => $car->status === 'available' && ! isset($seen[$car->external_id]))
            ->pluck('external_id');
        $stats['marked_sold'] = $gone->count();

        if (! $dryRun && $gone->isNotEmpty()) {
            foreach ($gone->chunk(1000) as $chunk) {
                Car::whereIn('external_id', $chunk)->update(['status' => 'sold']);
                // Keep the car row (PRD: mark sold, don't delete) but not its ~25
                // photo rows; thousands of cars leave AUCNET a day. Rebuilt if it returns.
                CarImage::whereIn('car_id', Car::whereIn('external_id', $chunk)->select('id'))->delete();
            }
            foreach ($gone as $externalId) {
                // Drop cached photos of cars that left the market.
                Storage::disk('local')->deleteDirectory('aucnet/'.str_replace('-', '/', substr($externalId, strlen(AucnetStockService::EXTERNAL_ID_PREFIX))));
            }
        }

        Log::info('aucnet:sync completed.', $stats + ['dry_run' => $dryRun]);
        $this->info(($dryRun ? 'dry-run: ' : '').collect($stats)->map(fn ($v, $k) => "{$k}={$v}")->implode(' '));

        return self::SUCCESS;
    }

    /**
     * @param  array{car: array<string, mixed>, images: list<string>}  $item
     */
    private function upsert(array $item, bool $keepHidden): void
    {
        DB::transaction(function () use ($item, $keepHidden): void {
            $attributes = $item['car'];
            if ($keepHidden) {
                // An admin hid this car; a feed update must not un-hide it.
                unset($attributes['status']);
            }

            $car = Car::withTrashed()->firstOrNew(['external_id' => $attributes['external_id']]);
            $car->fill($attributes);
            $car->deleted_at = null;
            $car->save();

            CarImage::where('car_id', $car->id)->delete();
            $now = now();
            CarImage::insert(array_map(fn (string $url, int $i) => [
                'car_id' => $car->id,
                'path' => $url,
                'sort_order' => $i,
                'is_primary' => $i === 0,
                'created_at' => $now,
                'updated_at' => $now,
            ], $item['images'], array_keys($item['images'])));
        });
    }
}
