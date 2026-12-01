<?php

namespace App\Http\Resources;

use App\Models\Car;
use App\Services\ExchangeRateService;
use App\Support\PublicMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Car
 */
class CarResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * Output shape per PRD §8.1. Field names are snake_case (matches the PRD's
     * documented JSON response, not the camelCase used in the legacy
     * src/data/cars.js — Stage 5's React API client maps the two).
     *
     * `price` maps from `price_jpy` and `mileage` maps from `mileage_km`
     * because the PRD response shape drops the unit suffixes.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'make' => $this->make,
            'model' => $this->model,
            'year' => (int) $this->year,
            'price' => $this->displayPrice(),
            // Exact customer yen for yen-quoted feed cars (AUCNET + margin), null
            // otherwise. The frontend shows it as-is: its cached rate can be a
            // day old in a long-open tab. Additive to the PRD §8.1 shape.
            'price_yen' => $this->source_price_jpy,
            'mileage' => (int) $this->mileage_km,
            'fuel' => $this->fuel,
            'transmission' => $this->transmission,
            'body_type' => $this->body_type,
            'engine_size' => $this->engine_size,
            'color' => $this->color,
            'drive_type' => $this->drive_type,
            'seats' => (int) $this->seats,
            'doors' => (int) $this->doors,
            'condition' => $this->condition,
            'source' => $this->source,
            'featured' => (bool) $this->featured,
            'badge' => $this->badge,
            'battery_capacity' => $this->battery_capacity,
            'motor_output' => $this->motor_output,
            'description' => $this->description,
            'images' => $this->whenLoaded('images', fn () => $this->images
                ->sortBy('sort_order')
                ->map(fn ($image) => PublicMedia::url($image->path))
                ->filter()
                ->values()
                ->all(),
                []),
        ];
    }

    /**
     * USD the frontend multiplies by the live rate to show yen. Yen-priced
     * feed cars (source_price_jpy, e.g. AUCNET + margin) are converted at that
     * same rate and not truncated, so the yen shown is exactly the stored yen.
     */
    private function displayPrice(): int|float
    {
        $rate = $this->source_price_jpy ? ExchangeRateService::currentRate() : null;

        return $rate !== null ? round($this->source_price_jpy / $rate, 4) : (int) $this->price_jpy;
    }
}
