<?php
/**
 * Admin nearest-store statistics.
 *
 * Closest store is location context only, not proof of trolley ownership.
 * Counts include every report row, including re-reports.
 */

declare(strict_types=1);

require_once __DIR__ . '/iga_stores.php';

/**
 * @return array<string, string> brand key => store JSON filename
 */
function brand_store_stat_files(): array
{
    return [
        'Coles' => 'coles_wa_stores.json',
        'Woolworths' => 'woolworths_wa_stores.json',
        'Aldi' => 'aldi_wa_stores.json',
        'IGA' => 'iga_wa_stores.json',
        'Spudshed' => 'spudshed_wa_stores.json',
        'Kmart' => 'kmart_wa_stores.json',
        'Bunnings' => 'bunnings_wa_stores.json',
        'BigW' => 'bigw_wa_stores.json',
    ];
}

/**
 * @return list<array{name: string, suburb: string, latitude: float, longitude: float}>
 */
function brand_store_stat_load(string $filename): array
{
    static $cache = [];
    if (isset($cache[$filename])) {
        return $cache[$filename];
    }

    $path = dirname(__DIR__) . '/' . $filename;
    if (!is_readable($path)) {
        $cache[$filename] = [];
        return $cache[$filename];
    }

    $json = file_get_contents($path);
    if ($json === false) {
        $cache[$filename] = [];
        return $cache[$filename];
    }

    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['stores']) || !is_array($data['stores'])) {
        $cache[$filename] = [];
        return $cache[$filename];
    }

    $stores = [];
    foreach ($data['stores'] as $store) {
        if (!is_array($store)) {
            continue;
        }
        $name = isset($store['name']) && is_string($store['name']) ? trim($store['name']) : '';
        $lat = isset($store['latitude']) ? (float)$store['latitude'] : null;
        $lon = isset($store['longitude']) ? (float)$store['longitude'] : null;
        if ($name === '' || $lat === null || $lon === null) {
            continue;
        }
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            continue;
        }
        $stores[] = [
            'name' => $name,
            'suburb' => isset($store['suburb']) && is_string($store['suburb']) ? trim($store['suburb']) : '',
            'latitude' => $lat,
            'longitude' => $lon,
        ];
    }

    $cache[$filename] = $stores;
    return $cache[$filename];
}

/**
 * @param list<mixed> $brands
 */
function brand_store_stat_report_has_brand(array $brands, string $brand): bool
{
    if (in_array($brand, $brands, true)) {
        return true;
    }
    if ($brand === 'BigW' && in_array('Big W', $brands, true)) {
        return true;
    }
    return false;
}

/**
 * @param list<array{name: string, suburb: string, latitude: float, longitude: float}> $stores
 */
function brand_store_stat_nearest_index(array $stores, float $latitude, float $longitude): ?int
{
    $bestIndex = null;
    $bestKm = null;

    foreach ($stores as $index => $store) {
        $km = iga_haversine_km($latitude, $longitude, $store['latitude'], $store['longitude']);
        if ($bestKm === null || $km < $bestKm) {
            $bestKm = $km;
            $bestIndex = (int)$index;
        }
    }

    return $bestIndex;
}

/**
 * @param list<array<string, mixed>> $reports
 * @return array{brands: list<array<string, mixed>>, overallAvgDistanceKm: float|null, overallCount: int, overallRereportCount: int}
 */
function brand_store_stats_from_reports(array $reports): array
{
    $out = [];
    $overallCount = 0;
    $overallRereportCount = 0;
    $overallDistanceSum = 0.0;

    foreach (brand_store_stat_files() as $brand => $filename) {
        $stores = brand_store_stat_load($filename);
        $storeRows = [];
        foreach ($stores as $index => $store) {
            $storeRows[$index] = [
                'name' => $store['name'],
                'suburb' => $store['suburb'],
                'reportCount' => 0,
                'rereportCount' => 0,
                'distanceSumKm' => 0.0,
            ];
        }

        $brandReports = 0;
        $brandRereports = 0;
        $brandDistanceSum = 0.0;

        foreach ($reports as $report) {
            if (!is_array($report)) {
                continue;
            }
            $brands = $report['brands'] ?? [];
            if (!is_array($brands) || !brand_store_stat_report_has_brand($brands, $brand)) {
                continue;
            }
            if (!isset($report['latitude'], $report['longitude'])) {
                continue;
            }
            $lat = (float)$report['latitude'];
            $lon = (float)$report['longitude'];
            if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                continue;
            }

            $nearestIndex = brand_store_stat_nearest_index($stores, $lat, $lon);
            if ($nearestIndex === null || !isset($storeRows[$nearestIndex])) {
                continue;
            }

            $distanceKm = iga_haversine_km(
                $lat,
                $lon,
                $stores[$nearestIndex]['latitude'],
                $stores[$nearestIndex]['longitude']
            );
            $isRereport = isset($report['originalReportId']) && $report['originalReportId'] !== null && $report['originalReportId'] !== '';
            $storeRows[$nearestIndex]['reportCount']++;
            $storeRows[$nearestIndex]['distanceSumKm'] += $distanceKm;
            $brandReports++;
            $brandDistanceSum += $distanceKm;
            $overallCount++;
            $overallDistanceSum += $distanceKm;
            if ($isRereport) {
                $storeRows[$nearestIndex]['rereportCount']++;
                $brandRereports++;
                $overallRereportCount++;
            }
        }

        $storesOut = [];
        foreach ($storeRows as $row) {
            $count = (int)$row['reportCount'];
            $storesOut[] = [
                'name' => $row['name'],
                'suburb' => $row['suburb'],
                'reportCount' => $count,
                'rereportCount' => (int)$row['rereportCount'],
                'avgDistanceKm' => $count > 0 ? round($row['distanceSumKm'] / $count, 2) : null,
            ];
        }

        usort($storesOut, static function (array $a, array $b): int {
            if ($a['reportCount'] !== $b['reportCount']) {
                return $b['reportCount'] <=> $a['reportCount'];
            }
            return strcasecmp((string)$a['name'], (string)$b['name']);
        });

        $out[] = [
            'brand' => $brand,
            'reportCount' => $brandReports,
            'rereportCount' => $brandRereports,
            'avgDistanceKm' => $brandReports > 0 ? round($brandDistanceSum / $brandReports, 2) : null,
            'stores' => $storesOut,
        ];
    }

    return [
        'brands' => $out,
        'overallAvgDistanceKm' => $overallCount > 0 ? round($overallDistanceSum / $overallCount, 2) : null,
        'overallCount' => $overallCount,
        'overallRereportCount' => $overallRereportCount,
    ];
}
