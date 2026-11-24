<?php

namespace App\Services;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use RuntimeException;

/**
 * AUCNET shared-inventory feed (spec: aucnet_car_data_specification_20260318.xlsx).
 *
 * Transport: AUCNET drops a full snapshot `aucnet_data.json` on an
 * IP-allowlisted SFTP server three times a day (08:45 / 12:45 / 18:45 JST).
 * Every car in their inventory is in every file; a car missing from the file
 * has left the market. Primary key is (INVENTORY_YEAR, INVENTORY_NO) and
 * UPDATED_DATE says whether a row changed.
 *
 * Images are NOT in the JSON. They live on an image host that is also
 * IP-allowlisted, at
 *   {image_base_url}/stock/{YEAR}/{NO[0..2]}/{NO[3..5]}/{NO}_{NN}.jpg   (NN = 01..30)
 *   {image_base_url}/stock/{YEAR}/{NO[0..2]}/{NO[3..5]}/{NO}_exb_en.jpg (auction sheet, EN)
 * Browsers can't reach that host, so car_images point at our own
 * /api/v1/media/aucnet/... route, which fetches + caches on first view
 * (AucnetImageController). The NN is suffixed with the IMAGE_DATE so an
 * updated photo gets a new URL and busts every cache in front of us.
 *
 * Only the vehicle feed is handled; aucnet_truck.json uses a different image
 * scheme (explicit IMAGEn_URI fields) and isn't wired.
 */
class AucnetStockService
{
    public const EXTERNAL_ID_PREFIX = 'aucnet-';

    private const FUEL = ['1' => 'gasoline', '2' => 'diesel', '4' => 'ev', '5' => 'hybrid', '7' => 'ev'];

    private const BODY = [
        '10' => 'Sedan', '11' => 'Coupe', '12' => 'Hatchback', '13' => 'Convertible',
        '14' => 'Wagon', '15' => 'Minivan', '16' => 'SUV', '17' => 'Truck', '18' => 'Van',
        '19' => 'Van', '20' => 'Truck', '21' => 'Bus', '22' => 'Truck', '23' => 'Van',
    ];

    private const COLOR = [
        '1' => 'White', '2' => 'Pearl', '3' => 'Beige', '4' => 'Silver', '5' => 'Gray',
        '6' => 'Gunmetal', '7' => 'Black', '8' => 'Pink', '9' => 'Purple', '10' => 'Wine Red',
        '11' => 'Red', '12' => 'Yellow', '13' => 'Orange', '14' => 'Gold', '15' => 'Brown',
        '16' => 'Light Blue', '17' => 'Blue', '18' => 'Dark Blue', '19' => 'Green',
        '20' => 'Maziora', '21' => 'Other',
    ];

    /** SELF_SCORE_TOTAL code → score. AIS_SCORE_TOTAL is already the score (with "35" = 3.5). */
    private const SELF_SCORE = [
        '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6',
        '7' => 'S', '8' => '3.5', '9' => '4.5', '10' => 'R',
    ];

    private const EQUIPMENT = [
        'AIR_CONDITION' => 'A/C', 'NAVI' => 'Navigation', 'BACKCAMERA' => 'Back camera',
        'SMART_KEY' => 'Smart key', 'KEYLESS' => 'Keyless entry', 'SUNROOF' => 'Sunroof',
        'LEATHER_SEAT' => 'Leather seats', 'AW' => 'Alloy wheels', 'ETC' => 'ETC',
        'AIRBAG' => 'Airbag', 'ABS' => 'ABS',
    ];

    private const MILEAGE_WARNING = ['1' => 'Mileage unknown', '2' => 'Mileage tampered', '3' => 'Odometer replaced'];

    public static function externalId(string $year, string $no): string
    {
        return self::EXTERNAL_ID_PREFIX.$year.'-'.$no;
    }

    public function isConfigured(): bool
    {
        $host = (string) config('filesystems.disks.aucnet_sftp.host', '');

        return $host !== '' && ! str_starts_with($host, 'CHANGE_ME');
    }

    /**
     * Copy the snapshot from SFTP to local disk and return its absolute path.
     * Streamed — the file can be hundreds of MB.
     */
    public function download(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('AUCNET SFTP is not configured.');
        }

        $remote = (string) config('services.aucnet.file', 'aucnet_data.json');
        $local = Storage::disk('local');
        $target = 'aucnet/'.basename($remote);

        $stream = Storage::disk('aucnet_sftp')->readStream($remote);
        try {
            $local->writeStream($target, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $local->path($target);
    }

    /**
     * Stream car rows out of the snapshot without loading it all into memory.
     * The envelope isn't pinned down in the spec (sample download expired),
     * so accept both a bare top-level array and an object wrapping one.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function records(string $path): Generator
    {
        $items = Items::fromFile($path, ['decoder' => new ExtJsonDecoder(true)]);

        foreach ($items as $value) {
            if (! is_array($value)) {
                continue;
            }
            if (array_key_exists('INVENTORY_NO', $value)) {
                yield $value;

                continue;
            }
            // ponytail: a wrapped envelope ({"data": [...]}) gets decoded whole here;
            // pass a JSON pointer to Items::fromFile once the real shape is known.
            foreach ($value as $row) {
                if (is_array($row) && array_key_exists('INVENTORY_NO', $row)) {
                    yield $row;
                }
            }
        }
    }

    /**
     * Map one AUCNET row to the cars/car_images shape. Returns null when the
     * row can't be listed honestly (no price, no year, no id) — we skip
     * rather than invent a value.
     *
     * @param  array<string, mixed>  $row
     * @return array{car: array<string, mixed>, images: list<string>}|null
     */
    public function normalize(array $row, float $jpyPerUsd): ?array
    {
        $year = $this->str($row, 'INVENTORY_YEAR');
        $no = $this->str($row, 'INVENTORY_NO');
        if (! preg_match('/^\d{4}$/', $year) || ! preg_match('/^\d{8}$/', $no)) {
            return null;
        }

        $priceJpy = (int) ($row['WHOLESALE_PRICE'] ?? 0) ?: (int) ($row['STRIKE_PRICE'] ?? 0);
        $modelYear = $this->modelYear($row);
        if ($priceJpy <= 0 || $modelYear === null || $jpyPerUsd <= 0) {
            return null;
        }

        $score = $this->score($row);
        $exhaust = strtoupper($this->str($row, 'EXHAUST'));
        $isKw = $this->str($row, 'EXHAUST_CD') === '2';
        $mileage = (int) $this->str($row, 'MILEAGE');
        if ($this->str($row, 'MILEAGE_FLAG') === '1') {
            $mileage = (int) round($mileage * 1.609344);
        }
        $seats = (int) ($row['CAPACITY_CD'] ?? 0);
        $doors = (int) $this->str($row, 'DOOR_CD');

        return [
            'car' => [
                'external_id' => self::externalId($year, $no),
                'chassis_code' => $this->str($row, 'MODEL_CD') ?: null,
                'auction_house' => 'AUCNET',
                'auction_grade' => $score,
                'source_updated_at' => $this->str($row, 'UPDATED_DATE') ?: null,
                'make' => $this->titleCase($this->str($row, 'MAKER_EN')) ?: 'Unknown',
                'model' => $this->titleCase($this->str($row, 'CARNAME_EN')) ?: 'Unknown',
                'year' => $modelYear,
                // `price_jpy` holds USD (see BLOCKERS.md 2026-06-10); the frontend
                // converts back to yen at the live MUFG rate.
                'price_jpy' => round($priceJpy / $jpyPerUsd, 2),
                'mileage_km' => max(0, $mileage),
                'fuel' => self::FUEL[$this->str($row, 'FUEL_CD')] ?? 'gasoline',
                'transmission' => in_array($this->str($row, 'MISSION_CD'), ['1', '3'], true) ? 'manual' : 'automatic',
                'body_type' => self::BODY[$this->str($row, 'BODYTYPE_CD')] ?? 'Other',
                'engine_size' => match (true) {
                    $exhaust === 'RE' => 'Rotary',
                    ! $isKw && (int) $exhaust > 0 => rtrim(rtrim(number_format((int) $exhaust / 1000, 1), '0'), '.').'L',
                    default => null,
                },
                'motor_output' => $isKw && (int) $exhaust > 0 ? ((int) $exhaust).' kW' : null,
                'color' => self::COLOR[$this->str($row, 'COLOR_CD1')] ?? 'Unknown',
                'drive_type' => $this->str($row, 'DRIVE_CD') === '4' ? '4wd' : '2wd',
                'seats' => $seats > 0 && $seats < 256 ? $seats : 5,
                'doors' => $doors > 0 && $doors < 256 ? $doors : 4,
                'condition' => $this->condition($row, $score),
                'source' => 'api',
                'status' => 'available',
                'description' => $this->description($row, $score),
            ],
            'images' => $this->imageUrls($row, $year, $no),
        ];
    }

    /**
     * Fetch one image from AUCNET's (IP-allowlisted) image host.
     * $file is the route's filename: "01-20221010101010.jpg" or "exb_en-….jpg".
     */
    public function fetchImage(string $year, string $no, string $file): ?string
    {
        $base = rtrim((string) config('services.aucnet.image_base_url', ''), '/');
        if ($base === '' || str_starts_with($base, 'CHANGE_ME')) {
            return null;
        }

        $name = preg_replace('/(-\d+)?\.jpg$/', '', $file);
        $url = sprintf('%s/stock/%s/%s/%s/%s_%s.jpg', $base, $year, substr($no, 0, 3), substr($no, 3, 3), $no, $name);

        try {
            $response = Http::timeout(15)->get($url);
        } catch (ConnectionException) {
            return null;
        }

        // Don't cache an HTML error page that came back as 200.
        if (! $response->successful() || ! str_starts_with((string) $response->header('Content-Type'), 'image/')) {
            return null;
        }

        return $response->body();
    }

    /**
     * Photos 1..30 that AUCNET flags as present, then the English auction
     * sheet last (same ordering convention as the One-Price gallery).
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function imageUrls(array $row, string $year, string $no): array
    {
        $urls = [];
        for ($n = 1; $n <= 30; $n++) {
            if ($this->str($row, 'IMAGEEXIST_FLAG'.$n) !== '1') {
                continue;
            }
            $urls[] = $this->mediaUrl($year, $no, sprintf('%02d', $n), $this->str($row, 'IMAGE_DATE'.$n));
        }
        // The exhibit sheet always exists per spec.
        $urls[] = $this->mediaUrl($year, $no, 'exb_en', $this->str($row, 'IMAGE_DATE_EXHIBIT'));

        return $urls;
    }

    private function mediaUrl(string $year, string $no, string $name, string $date): string
    {
        $version = preg_replace('/\D/', '', $date) ?: '0';

        return route('media.aucnet', ['year' => $year, 'no' => $no, 'file' => "{$name}-{$version}.jpg"]);
    }

    /** @param  array<string, mixed>  $row */
    private function modelYear(array $row): ?int
    {
        $registration = (int) ($row['REGISTRATION'] ?? 0); // yyyymm
        $year = intdiv($registration, 100);
        if ($year < 1900) {
            $year = (int) $this->str($row, 'IMPORT_MODEL_YEAR');
        }

        return $year >= 1900 && $year <= (int) date('Y') + 1 ? $year : null;
    }

    /** @param  array<string, mixed>  $row */
    private function score(array $row): ?string
    {
        $ais = strtoupper($this->str($row, 'AIS_SCORE_TOTAL'));
        if ($ais !== '' && $ais !== 'XX') {
            return match ($ais) {
                '35' => '3.5',
                '45' => '4.5',
                default => $ais,
            };
        }

        return self::SELF_SCORE[$this->str($row, 'SELF_SCORE_TOTAL')] ?? null;
    }

    /** @param  array<string, mixed>  $row */
    private function condition(array $row, ?string $score): string
    {
        if ($this->str($row, 'ACCIDENT_FLAG') === '1' || $score === 'R') {
            return 'Repaired';
        }

        return match ($score) {
            'S', '6', '5.5' => 'Excellent',
            '5', '4.5' => 'Very Good',
            '4' => 'Good',
            '3.5', '3' => 'Fair',
            '2', '1' => 'Poor',
            default => 'Not graded',
        };
    }

    /** @param  array<string, mixed>  $row */
    private function description(array $row, ?string $score): string
    {
        $bits = [];

        // GRADE is full-width Japanese ("Ｓツーリング"); fold Ａ-Ｚ/０-９/space to ASCII.
        $grade = trim(mb_convert_kana($this->str($row, 'GRADE'), 'as').' '.$this->str($row, 'GRADE_SUB_EN'));
        if ($grade !== '') {
            $bits[] = 'Grade: '.$grade;
        }
        if ($score !== null) {
            $interior = $this->str($row, 'AIS_SCORE_INT');
            $exterior = $this->str($row, 'AIS_SCORE_EXT');
            $detail = $interior !== '' || $exterior !== ''
                ? " (interior {$interior}, exterior {$exterior})"
                : '';
            $bits[] = 'Inspection score: '.$score.$detail;
        }
        if ($warning = self::MILEAGE_WARNING[$this->str($row, 'MILEAGE_SYMBOL')] ?? null) {
            $bits[] = $warning;
        }

        $shaken = $this->str($row, 'INSPECT_EXPIRE_DATE'); // yyyymmdd
        if (strlen($shaken) === 8 && (int) $shaken > 0) {
            $bits[] = 'Shaken valid until: '.substr($shaken, 0, 4).'-'.substr($shaken, 4, 2);
        }

        $equipment = [];
        foreach (self::EQUIPMENT as $key => $label) {
            if (! in_array($this->str($row, $key), ['', '0'], true)) {
                $equipment[] = $label;
            }
        }
        if ($equipment !== []) {
            $bits[] = 'Equipment: '.implode(', ', $equipment);
        }

        if ($pref = $this->str($row, 'PREF_NAME')) {
            $bits[] = 'Location: '.$pref.', Japan';
        }
        if ($selling = $this->str($row, 'SELLING_POINT_EN')) {
            $bits[] = $selling;
        }
        if ($notice = $this->str($row, 'NOTICE_INFO_EN')) {
            $bits[] = 'Notes: '.$notice;
        }

        return implode(' · ', $bits);
    }

    /** @param  array<string, mixed>  $row */
    private function str(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function titleCase(string $raw): string
    {
        // Same casing rule as OnePriceStockService so "TOYOTA" from either
        // feed collapses to one "Toyota" make facet.
        return $raw === '' ? '' : ucwords(strtolower($raw));
    }
}
