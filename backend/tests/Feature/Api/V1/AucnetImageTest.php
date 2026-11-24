<?php

use App\Models\Car;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Config::set('services.aucnet.image_base_url', 'https://img.aucnet.test');
});

it('fetches the photo from AUCNET once, then serves it from disk', function () {
    Car::factory()->create(['external_id' => 'aucnet-2026-12345678', 'source' => 'api']);
    Http::fake(['img.aucnet.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg'])]);

    $url = '/api/v1/media/aucnet/2026/12345678/01-20261120100000.jpg';
    $this->get($url)->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=2592000, public');
    $this->get($url)->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'https://img.aucnet.test/stock/2026/123/456/12345678_01.jpg');
    Storage::disk('local')->assertExists('aucnet/2026/12345678/01-20261120100000.jpg');
});

it('maps the auction sheet to its _exb_en upstream file', function () {
    Car::factory()->create(['external_id' => 'aucnet-2026-12345678', 'source' => 'api']);
    Http::fake(['img.aucnet.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg'])]);

    $this->get('/api/v1/media/aucnet/2026/12345678/exb_en-0.jpg')->assertOk();

    Http::assertSent(fn ($request) => $request->url() === 'https://img.aucnet.test/stock/2026/123/456/12345678_exb_en.jpg');
});

it('refuses cars we do not list and upstream errors', function () {
    Http::fake(['img.aucnet.test/*' => Http::response('<html>denied</html>', 200, ['Content-Type' => 'text/html'])]);

    $this->get('/api/v1/media/aucnet/2026/87654321/01-0.jpg')->assertNotFound();
    Http::assertNothingSent();

    Car::factory()->create(['external_id' => 'aucnet-2026-12345678', 'source' => 'api']);
    $this->get('/api/v1/media/aucnet/2026/12345678/01-0.jpg')->assertNotFound();
    Storage::disk('local')->assertMissing('aucnet/2026/12345678/01-0.jpg');
});
