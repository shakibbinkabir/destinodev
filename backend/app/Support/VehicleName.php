<?php

namespace App\Support;

/**
 * Stock feeds send makes and models in CAPS. Title-case the plain words
 * ("TOYOTA LAND CRUISER" → "Toyota Land Cruiser") but leave codes and
 * acronyms as sent: "BMW", "CX-5", "RAV4", "GT-R", "N-WGN". A blanket
 * ucwords(strtolower()) turned those into "Bmw", "Cx-5" and "Gt-R".
 *
 * Shared by every feed so the same make collapses to one filter facet.
 * ponytail: 4+ letter heuristic; 3-letter words ("VAN", "ACE") stay caps.
 */
class VehicleName
{
    public static function case(string $raw): string
    {
        return preg_replace_callback(
            '/\b[A-Z]{4,}\b/',
            static fn (array $m): string => ucfirst(strtolower($m[0])),
            preg_replace('/\s+/', ' ', trim($raw)), // AUCNET has "SERENA  WG"
        );
    }
}
