<?php
/**
 * IGA WA store lookup helpers.
 *
 * Reads iga_wa_stores.json and finds the nearest listed store by haversine
 * distance. Nearest store is location context only — not proof of ownership.
 */

declare(strict_types=1);

/**
 * @return list<array<string, mixed>>
 */
function iga_load_stores(): array
{
    static $stores = null;
    if (is_array($stores)) {
        return $stores;
    }

    $stores = [];
    $path = dirname(__DIR__) . '/iga_wa_stores.json';
    if (!is_readable($path)) {
        return $stores;
    }

    $json = file_get_contents($path);
    if ($json === false) {
        return $stores;
    }

    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['stores']) || !is_array($data['stores'])) {
        return $stores;
    }

    foreach ($data['stores'] as $store) {
        if (!is_array($store)) {
            continue;
        }
        $lat = isset($store['latitude']) ? (float)$store['latitude'] : null;
        $lon = isset($store['longitude']) ? (float)$store['longitude'] : null;
        $name = isset($store['name']) && is_string($store['name']) ? trim($store['name']) : '';
        if ($name === '' || $lat === null || $lon === null) {
            continue;
        }
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            continue;
        }
        $stores[] = $store;
    }

    return $stores;
}

function iga_haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 2 * $earthKm * asin(min(1.0, sqrt($a)));
}

/**
 * @return array{name: string, address: string, suburb: string, postcode: string|null, distanceKm: float}|null
 */
function iga_find_nearest_store(float $latitude, float $longitude): ?array
{
    $best = null;
    $bestKm = null;

    foreach (iga_load_stores() as $store) {
        $km = iga_haversine_km(
            $latitude,
            $longitude,
            (float)$store['latitude'],
            (float)$store['longitude']
        );
        if ($bestKm === null || $km < $bestKm) {
            $bestKm = $km;
            $best = $store;
        }
    }

    if ($best === null || $bestKm === null) {
        return null;
    }

    $postcode = $best['postcode'] ?? null;
    if ($postcode !== null && $postcode !== '') {
        $postcode = (string)$postcode;
    } else {
        $postcode = null;
    }

    return [
        'name' => (string)($best['name'] ?? ''),
        'address' => (string)($best['address'] ?? ''),
        'suburb' => (string)($best['suburb'] ?? ''),
        'postcode' => $postcode,
        'distanceKm' => round($bestKm, 2),
    ];
}

/**
 * Attach nearest-store context for an IGA report response.
 *
 * @param array<string, mixed> $entry
 * @return array<string, mixed>
 */
function iga_attach_nearest_store(array $entry, float $latitude, float $longitude): array
{
    $nearest = iga_find_nearest_store($latitude, $longitude);
    if ($nearest === null) {
        return $entry;
    }

    $entry['nearestIgaStore'] = $nearest;

    $suburb = isset($entry['suburb']) && is_string($entry['suburb']) ? trim($entry['suburb']) : '';
    if ($suburb === '' && $nearest['suburb'] !== '') {
        $entry['locationHint'] = 'near ' . $nearest['suburb'];
    }

    return $entry;
}
