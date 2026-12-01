<?php

use App\Models\Car;
use App\Models\CarImage;
use App\Services\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Config::set('services.aucnet.makers', '');
    Config::set('services.aucnet.price_markup_jpy', 0); // keeps the price maths below readable; markup has its own test
    setUsdJpy(150.0);
});

function setUsdJpy(float $rate): void
{
    Cache::put(ExchangeRateService::CACHE_KEY, ['rate' => $rate, 'fetched_at' => now()->toIso8601String()]);
}

/** One aucnet_data.json row, field names/codes per the AUCNET interface spec. */
function aucnetRow(array $overrides = []): array
{
    return array_merge([
        'INVENTORY_YEAR' => '2026',
        'INVENTORY_NO' => '12345678',
        'MAKER_CD' => '100',
        'MAKER_EN' => 'TOYOTA',
        'CARNAME_EN' => 'PRIUS',
        'GRADE' => 'S',
        'MODEL_CD' => 'DAA-ZVW51',
        'WHOLESALE_PRICE' => 1500000,
        'STRIKE_PRICE' => 0,
        'REGISTRATION' => 201905,
        'INSPECT_EXPIRE_DATE' => 20270531,
        'MILEAGE' => '45000',
        'MILEAGE_FLAG' => '0',
        'MILEAGE_SYMBOL' => '0',
        'FUEL_CD' => 5,
        'MISSION_CD' => '2',
        'BODYTYPE_CD' => 12,
        'EXHAUST' => '1797',
        'EXHAUST_CD' => '1',
        'COLOR_CD1' => 2,
        'DRIVE_CD' => '2',
        'CAPACITY_CD' => 5,
        'DOOR_CD' => '5',
        'AIS_SCORE_TOTAL' => '45',
        'AIS_SCORE_INT' => 'B',
        'AIS_SCORE_EXT' => 'B',
        'ACCIDENT_FLAG' => '2',
        'NAVI' => 1,
        'BACKCAMERA' => 1,
        'PREF_NAME' => 'Aichi',
        'SELLING_POINT_EN' => 'One owner.',
        'IMAGEEXIST_FLAG1' => '1',
        'IMAGEEXIST_FLAG2' => '1',
        'IMAGEEXIST_FLAG3' => '0',
        'IMAGE_DATE1' => '2026-11-20 10:00:00',
        'IMAGE_DATE2' => '2026-11-20 10:00:01',
        'IMAGE_DATE_EXHIBIT' => '2026-11-20 09:00:00',
        'UPDATED_DATE' => '2026-11-20 10:00:00',
    ], $overrides);
}

function aucnetFile(mixed $payload): string
{
    $path = tempnam(sys_get_temp_dir(), 'aucnet').'.json';
    file_put_contents($path, json_encode($payload));

    return $path;
}

it('no-ops while SFTP is not configured', function () {
    Config::set('filesystems.disks.aucnet_sftp.host', null);

    $this->artisan('aucnet:sync')->expectsOutputToContain('not configured')->assertExitCode(0);

    expect(Car::count())->toBe(0);
});

it('imports a car with mapped fields, a USD price and proxied image URLs', function () {
    $this->artisan('aucnet:sync', ['--file' => aucnetFile([aucnetRow()])])->assertExitCode(0);

    $car = Car::where('external_id', 'aucnet-2026-12345678')->firstOrFail();
    expect($car->only(['make', 'model', 'year', 'mileage_km', 'fuel', 'transmission', 'body_type', 'engine_size', 'color', 'drive_type', 'seats', 'doors', 'condition', 'auction_house', 'auction_grade', 'chassis_code', 'source', 'status']))
        ->toBe([
            'make' => 'Toyota', 'model' => 'Prius', 'year' => 2019, 'mileage_km' => 45000,
            'fuel' => 'hybrid', 'transmission' => 'automatic', 'body_type' => 'Hatchback',
            'engine_size' => '1.8L', 'color' => 'Pearl', 'drive_type' => '2wd', 'seats' => 5,
            'doors' => 5, 'condition' => 'Very Good', 'auction_house' => 'AUCNET',
            'auction_grade' => '4.5', 'chassis_code' => 'DAA-ZVW51', 'source' => 'api', 'status' => 'available',
        ]);
    // ¥1,500,000 at ¥150/$ — the column holds USD.
    expect((float) $car->price_jpy)->toBe(10000.0);
    expect($car->description)->toContain('Navigation, Back camera')->toContain('Shaken valid until: 2027-05');

    $paths = $car->images->pluck('path')->all();
    expect($paths)->toHaveCount(3);
    expect($paths[0])->toEndWith('/api/v1/media/aucnet/2026/12345678/01-20261120100000.jpg');
    expect($paths[1])->toEndWith('/02-20261120100001.jpg');
    expect($paths[2])->toEndWith('/exb_en-20261120090000.jpg'); // auction sheet last
    expect($car->images->first()->is_primary)->toBeTrue();
});

it('filters makers by name or code and skips rows without a price or year, inside a wrapped envelope', function () {
    Config::set('services.aucnet.makers', 'toyota, 120');

    $file = aucnetFile(['data' => [
        aucnetRow(),                                                                                 // TOYOTA by name
        aucnetRow(['INVENTORY_NO' => '00000001', 'MAKER_CD' => '120', 'MAKER_EN' => 'HONDA']),       // by code
        aucnetRow(['INVENTORY_NO' => '00000002', 'MAKER_CD' => '110', 'MAKER_EN' => 'NISSAN']),
        aucnetRow(['INVENTORY_NO' => '00000003', 'WHOLESALE_PRICE' => 0]),
        aucnetRow(['INVENTORY_NO' => '00000004', 'REGISTRATION' => 0]),
    ]]);

    $this->artisan('aucnet:sync', ['--file' => $file])
        ->expectsOutputToContain('rows=5 skipped=3')
        ->assertExitCode(0);

    expect(Car::orderBy('external_id')->pluck('external_id')->all())->toBe(['aucnet-2026-00000001', 'aucnet-2026-12345678']);
});

it('reads the zipped snapshot, cleans model names and skips Japanese-only names', function () {
    $zip = tempnam(sys_get_temp_dir(), 'aucnet').'.zip';
    $archive = new ZipArchive;
    $archive->open($zip, ZipArchive::CREATE);
    $archive->addFromString('aucnet_data.json', json_encode([
        aucnetRow(['MAKER_EN' => 'AUDI', 'CARNAME_EN' => 'AUDI A4 AVANT']),
        aucnetRow(['INVENTORY_NO' => '00000002', 'MAKER_EN' => 'MAZDA', 'CARNAME_EN' => 'CX-5']),
        aucnetRow(['INVENTORY_NO' => '00000003', 'MAKER_EN' => 'HONDA', 'CARNAME_EN' => 'Ｎ＿ＢＯＸ']),   // full-width → ASCII
        aucnetRow(['INVENTORY_NO' => '00000004', 'MAKER_EN' => 'ISUZU', 'CARNAME_EN' => 'ミゼット']),   // no English known → skipped
        aucnetRow(['INVENTORY_NO' => '00000005', 'MAKER_EN' => 'ROVER', 'CARNAME_EN' => 'ROVER RANGE ROVER SPORT']),
        aucnetRow(['INVENTORY_NO' => '00000006', 'MAKER_EN' => 'BMW', 'CARNAME_EN' => 'MINI COOPER S']),
    ]));
    $archive->close();

    $this->artisan('aucnet:sync', ['--file' => $zip])->expectsOutputToContain('rows=6 skipped=1')->assertExitCode(0);

    expect(Car::orderBy('make')->get(['make', 'model'])->toArray())->toBe([
        ['make' => 'Audi', 'model' => 'A4 Avant'],
        ['make' => 'Honda', 'model' => 'N BOX'],
        ['make' => 'Land Rover', 'model' => 'Range Rover Sport'],
        ['make' => 'Mazda', 'model' => 'CX-5'],
        ['make' => 'Mini', 'model' => 'Cooper S'],
    ]);
});

it('maps trucks: translated name, body style from GRADE, truck defaults', function () {
    $this->artisan('aucnet:sync', ['--file' => aucnetFile([aucnetRow([
        'MAKER_EN' => 'MITSUBISHI FUSOU', 'CARNAME_EN' => 'キャンター', 'CARCATEGORY_CD' => 4, 'BODYTYPE_CD' => 0,
        'GRADE' => 'ワイド　アルミウイング', 'DOOR_CD' => '0', 'CAPACITY_CD' => 99, 'AIS_SCORE_TOTAL' => null,
    ])])])->assertExitCode(0);

    $truck = Car::firstOrFail();
    expect($truck->only(['make', 'model', 'body_type', 'doors', 'seats']))
        ->toBe(['make' => 'Mitsubishi Fuso', 'model' => 'Canter', 'body_type' => 'Truck', 'doors' => 2, 'seats' => 3]);
    expect($truck->description)->toStartWith('Body: Wing truck')->not->toContain('Grade:');
});

it('shows exactly AUCNET price + markup in yen, whatever the rate does after the sync', function () {
    Config::set('services.aucnet.price_markup_jpy', 50000);
    $file = aucnetFile([aucnetRow()]); // WHOLESALE_PRICE ¥1,500,000

    $this->artisan('aucnet:sync', ['--file' => $file])->assertExitCode(0);
    $car = Car::firstOrFail();
    expect($car->source_price_jpy)->toBe(1550000);
    expect((float) $car->price_jpy)->toBe(10333.33); // USD for filters, at the sync rate

    // The rate moves 5% with no resync: the yen the frontend computes (round(price × rate)) is unchanged.
    setUsdJpy(157.35);
    $data = $this->getJson("/api/v1/cars/{$car->id}")->assertOk()->json('data');
    expect((int) round($data['price'] * 157.35))->toBe(1550000);
    expect($data['price_yen'])->toBe(1550000); // what the frontend displays

    // A new markup reprices unchanged rows on the next run.
    Config::set('services.aucnet.price_markup_jpy', 60000);
    $this->artisan('aucnet:sync', ['--file' => $file])->expectsOutputToContain('repriced=1')->assertExitCode(0);
    expect($car->fresh()->source_price_jpy)->toBe(1560000);
});

it('marks vanished AUCNET cars sold but never One-Price cars', function () {
    $oneprice = Car::factory()->create(['external_id' => '968221597', 'source' => 'api', 'status' => 'available']);
    $gone = Car::factory()->has(CarImage::factory()->count(2), 'images')
        ->create(['external_id' => 'aucnet-2025-99999999', 'source' => 'api', 'status' => 'available']);
    Storage::disk('local')->put('aucnet/2025/99999999/01-0.jpg', 'jpeg');

    $this->artisan('aucnet:sync', ['--file' => aucnetFile([aucnetRow()])])->assertExitCode(0);

    expect($gone->fresh()->status)->toBe('sold');
    expect($gone->images()->count())->toBe(0); // row kept, photo rows dropped
    expect($oneprice->fresh()->status)->toBe('available');
    Storage::disk('local')->assertMissing('aucnet/2025/99999999/01-0.jpg');
});

it('aborts without marking anything sold when the snapshot is empty or broken', function () {
    $car = Car::factory()->create(['external_id' => 'aucnet-2025-99999999', 'source' => 'api', 'status' => 'available']);

    $this->artisan('aucnet:sync', ['--file' => aucnetFile([])])->assertExitCode(1);

    $broken = tempnam(sys_get_temp_dir(), 'aucnet');
    file_put_contents($broken, '[{"INVENTORY_YEAR":"2026","INVENTORY_NO":"1234');
    $this->artisan('aucnet:sync', ['--file' => $broken])->assertExitCode(1);

    expect($car->fresh()->status)->toBe('available');
});

it('skips unchanged rows, re-prices on rate drift, and keeps admin-hidden cars hidden', function () {
    $file = aucnetFile([aucnetRow()]);
    $this->artisan('aucnet:sync', ['--file' => $file])->assertExitCode(0);

    $this->artisan('aucnet:sync', ['--file' => $file])
        ->expectsOutputToContain('unchanged=1 repriced=0 created=0 updated=0')
        ->assertExitCode(0);

    setUsdJpy(160.0);
    $this->artisan('aucnet:sync', ['--file' => $file])->expectsOutputToContain('repriced=1')->assertExitCode(0);
    $car = Car::where('external_id', 'aucnet-2026-12345678')->firstOrFail();
    expect((float) $car->price_jpy)->toBe(9375.0);

    $car->update(['status' => 'hidden']);
    $this->artisan('aucnet:sync', ['--file' => aucnetFile([aucnetRow(['UPDATED_DATE' => '2026-11-21 08:00:00', 'WHOLESALE_PRICE' => 1440000])])])
        ->expectsOutputToContain('updated=1')
        ->assertExitCode(0);
    expect($car->fresh()->only(['status', 'price_jpy']))->toBe(['status' => 'hidden', 'price_jpy' => '9000.00']);

    // Leaving the feed doesn't turn a hidden car into a (publicly viewable) sold one.
    $this->artisan('aucnet:sync', ['--file' => aucnetFile([aucnetRow(['INVENTORY_NO' => '00000009'])])])
        ->expectsOutputToContain('marked_sold=0')
        ->assertExitCode(0);
    expect($car->fresh()->status)->toBe('hidden');
});

it('One-Price stock:sync does not mark AUCNET cars sold', function () {
    Config::set('services.one_price_stock.base_url', 'https://jdmauction.live/oneprice/api');
    Config::set('services.one_price_stock.username', 'destino');
    Config::set('services.one_price_stock.key', 'test-key');
    $aucnet = Car::factory()->create(['external_id' => 'aucnet-2026-12345678', 'source' => 'api', 'status' => 'available', 'make' => 'Toyota', 'model' => 'Prius']);

    Http::fake(['jdmauction.live/*' => Http::response([
        'status' => 'SUCCESS', 'code' => 200, 'currentPage' => 0, 'totalPages' => 1,
        'auctionData' => [['id' => 1, 'bid' => '1', 'companyEn' => 'TOYOTA', 'modelNameEn' => 'PRIUS', 'modelYearEn' => '2019', 'startPriceNum' => '1000', 'result' => 'Available']],
    ])]);

    $this->artisan('stock:sync', ['--maker' => '9', '--model' => '718'])->assertExitCode(0);

    expect($aucnet->fresh()->status)->toBe('available');
});
