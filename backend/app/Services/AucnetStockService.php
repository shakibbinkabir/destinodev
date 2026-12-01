<?php

namespace App\Services;

use App\Support\VehicleName;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use RuntimeException;
use ZipArchive;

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
 * We pull the .zip twin of the snapshot: the 2026-11-27 sample was 39 MB
 * zipped vs 390 MB raw (73,829 cars), and we stream straight out of the zip.
 * Mapping verified against that sample. Field values arrive as a mix of JSON
 * strings and ints, hence str() everywhere.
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

    /**
     * AUCNET maker groupings → the brand buyers search for and the site's
     * brand grid uses (src/data/brandCatalog.js). Plus one AUCNET misspelling.
     */
    private const MAKE_ALIAS = [
        'ROVER' => 'LAND ROVER', 'INFINITY' => 'INFINITI', 'MCC' => 'SMART',
        'MITSUBISHI FUSOU' => 'MITSUBISHI FUSO',
    ];

    /**
     * English for the commonest names AUCNET leaves in Japanese (CARNAME_EN
     * falls back to Japanese when its lookup fails). Covers ~40% of those
     * rows in the 2026-11 sample; the rest are skipped.
     */
    private const JAPANESE_NAMES = [
        'エルフ' => 'Elf', 'デュトロ' => 'Dutro', 'ハイエース' => 'Hiace', 'キャンター' => 'Canter',
        'ダイナ' => 'Dyna', 'トヨエース' => 'Toyoace', 'ハイゼット' => 'Hijet', 'ファイター' => 'Fighter',
        'フォワード' => 'Forward', 'レンジャー' => 'Ranger', 'ボンゴ' => 'Bongo', 'アルファード' => 'Alphard',
    ];

    /**
     * Truck body style. AUCNET puts it in GRADE, in Japanese ("ウイング"); the
     * English labels are AUCNET's own truck body types (spec row 188). First
     * keyword hit wins, so the more specific ones come first.
     */
    private const TRUCK_BODY = [
        'ウイング' => 'Wing truck', 'ウィング' => 'Wing truck',
        '冷凍' => 'Refrigeration truck', '冷蔵' => 'Refrigeration truck', '保冷' => 'Refrigeration truck',
        'クレーン' => 'Cargo crane', 'ダンプ' => 'Dump & mixer truck', 'ミキサー' => 'Dump & mixer truck',
        'パッカー' => 'Packer & arm roll', 'アームロール' => 'Packer & arm roll',
        'トラクタ' => 'Tractor & trailer', 'トレーラー' => 'Tractor & trailer',
        'ローダー' => 'Loader truck', '車両運搬' => 'Loader truck', '重機運搬' => 'Loader truck',
        '平ボディ' => 'Flat body & chassis', 'キャブシャーシ' => 'Flat body & chassis', 'アルミ平' => 'Flat body & chassis',
        'Wキャブ' => 'Double cab', 'バス' => 'Bus', 'バン' => 'Box truck',
        '高所作業' => 'Special purpose truck', 'タンク' => 'Special purpose truck', 'バキューム' => 'Special purpose truck',
        '散水' => 'Special purpose truck', '特装' => 'Special purpose truck',
    ];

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

        $remote = (string) config('services.aucnet.file', 'aucnet_data.json.zip');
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
     * Stream car rows out of the snapshot (.json, or .zip holding one .json)
     * without loading it into memory. The real file is a bare top-level
     * array; an object wrapping one is accepted too, in case AUCNET changes it.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function records(string $path): Generator
    {
        $options = ['decoder' => new ExtJsonDecoder(true)];

        if (str_ends_with(strtolower($path), '.zip')) {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true || $zip->numFiles < 1) {
                throw new RuntimeException("Cannot open AUCNET zip: {$path}");
            }
            $items = Items::fromStream($zip->getStream((string) $zip->getNameIndex(0)), $options);
        } else {
            $items = Items::fromFile($path, $options);
        }

        foreach ($items as $value) {
            if (! is_array($value)) {
                continue;
            }
            if (array_key_exists('INVENTORY_NO', $value)) {
                yield $value;

                continue;
            }
            // ponytail: a wrapped envelope ({"data": [...]}) would be decoded whole here.
            // Not what AUCNET sends today; pass a JSON pointer if they ever switch.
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
        $rawMake = $this->str($row, 'MAKER_EN');
        $make = self::MAKE_ALIAS[$rawMake] ?? $rawMake;
        // AUCNET falls back to the Japanese name when its English lookup fails
        // (426 cars in the sample). Full-width letters fold to ASCII ("Ｎ＿ＢＯＸ" →
        // "N BOX"); common truck names are translated; the rest can't be listed
        // on an English site and are skipped.
        $model = str_replace('_', ' ', mb_convert_kana($this->str($row, 'CARNAME_EN'), 'as'));
        $model = self::JAPANESE_NAMES[$model] ?? $model;
        if ($priceJpy <= 0 || $modelYear === null || $jpyPerUsd <= 0 || $model === '' || ! $this->isAscii($model)) {
            return null;
        }
        // Destino's margin on every AUCNET car, quoted FOB. Rownak, 2026-12-01: AUCNET price + ¥50,000.
        $yen = $priceJpy + (int) config('services.aucnet.price_markup_jpy', 0);
        $isTruck = $this->str($row, 'CARCATEGORY_CD') === '4'; // AUCNET "Bus / Truck"

        // MINI is filed under BMW ("MINI COOPER S", 741 cars in the sample).
        if ($make === 'BMW' && str_starts_with($model, 'MINI ')) {
            $make = 'MINI';
        }
        // Imports repeat the maker: MAKER_EN "AUDI", CARNAME_EN "AUDI A4 AVANT";
        // "ROVER RANGE ROVER…", "SMART FORTWO" under MCC.
        foreach (array_unique([$make, $rawMake]) as $prefix) {
            if ($prefix !== '' && str_starts_with($model, $prefix.' ')) {
                $model = substr($model, strlen($prefix) + 1);
                break;
            }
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
                'make' => VehicleName::case($make) ?: 'Unknown',
                'model' => VehicleName::case($model),
                'year' => $modelYear,
                // The yen the customer sees, exact (CarResource converts it at the
                // live rate). `price_jpy` is USD (BLOCKERS.md 2026-06-10), kept
                // for SQL price filters/sorting.
                'source_price_jpy' => $yen,
                'price_jpy' => round($yen / $jpyPerUsd, 2),
                'mileage_km' => max(0, $mileage),
                'fuel' => self::FUEL[$this->str($row, 'FUEL_CD')] ?? 'gasoline',
                'transmission' => in_array($this->str($row, 'MISSION_CD'), ['1', '3'], true) ? 'manual' : 'automatic',
                'body_type' => self::BODY[$this->str($row, 'BODYTYPE_CD')] ?? ($isTruck ? 'Truck' : 'Other'),
                'engine_size' => match (true) {
                    $exhaust === 'RE' => 'Rotary',
                    ! $isKw && (int) $exhaust > 0 => rtrim(rtrim(number_format((int) $exhaust / 1000, 1), '0'), '.').'L',
                    default => null,
                },
                'motor_output' => $isKw && (int) $exhaust > 0 ? ((int) $exhaust).' kW' : null,
                'color' => self::COLOR[$this->str($row, 'COLOR_CD1')] ?? 'Unknown',
                'drive_type' => $this->str($row, 'DRIVE_CD') === '4' ? '4wd' : '2wd',
                'seats' => $seats > 0 && $seats < 99 ? $seats : ($isTruck ? 3 : 5), // 99 = unknown in the feed
                'doors' => $doors > 0 && $doors < 256 ? $doors : ($isTruck ? 2 : 4),
                'condition' => $this->condition($row, $score),
                'source' => 'api',
                'status' => 'available',
                'description' => $this->description($row, $score, $isTruck),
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
    private function description(array $row, ?string $score, bool $isTruck): string
    {
        $bits = [];

        if ($isTruck) {
            $grade = mb_convert_kana($this->str($row, 'GRADE'), 'as');
            foreach (self::TRUCK_BODY as $keyword => $label) {
                if (str_contains($grade, $keyword)) {
                    $bits[] = 'Body: '.$label;
                    break;
                }
            }
        }

        // GRADE is full-width Japanese; fold Ａ-Ｚ/０-９ to ASCII and keep it only if
        // that's all it was ("Ｇ" → "G"). ~70% are real Japanese ("ベースグレード") — dropped.
        $grade = trim(mb_convert_kana($this->str($row, 'GRADE'), 'as'));
        if ($grade !== '' && $this->isAscii($grade)) {
            $bits[] = 'Grade: '.$grade;
        }
        if ($gradeNote = $this->str($row, 'GRADE_SUB_EN')) {
            $bits[] = $gradeNote;
        }
        if ($score !== null) {
            $interior = $this->str($row, 'AIS_SCORE_INT');
            $exterior = $this->str($row, 'AIS_SCORE_EXT');
            $parts = array_filter([
                $interior !== '' ? "interior {$interior}" : null,
                $exterior !== '' ? "exterior {$exterior}" : null,
            ]);
            $bits[] = 'Inspection score: '.$score.($parts !== [] ? ' ('.implode(', ', $parts).')' : '');
        }
        if ($this->str($row, 'HANDLE_CD') === '2') {
            $bits[] = 'Left-hand drive';
        }
        if ($warning = self::MILEAGE_WARNING[$this->str($row, 'MILEAGE_SYMBOL')] ?? null) {
            $bits[] = $warning;
        }

        $shaken = $this->str($row, 'INSPECT_EXPIRE_DATE'); // yyyymmdd, dd may be 00
        if (strlen($shaken) === 8 && substr($shaken, 0, 6) >= date('Ym')) {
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

    private function isAscii(string $text): bool
    {
        return ! preg_match('/[^\x20-\x7E]/', $text);
    }
}
