<?php

namespace App\Http\Controllers;

use App\Services\FlightPatternService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class FlightController extends Controller
{
    // =========================================================================
    // 🕵️ HELPER PRIVADO: REGISTRAR ACTIVIDAD
    // =========================================================================
    private function logAction($action, $details)
    {
        try {
            $userId = auth()->id();
            if ($userId) {
                DB::table('logs')->insert([
                    'user_id'    => $userId,
                    'action'     => $action,
                    'details'    => $details,
                    'ip_address' => request()->ip(),
                    'level'      => 'info',
                    'created_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {}
    }

    // =========================================================================
    // 1. GET FLIGHT DATA (ADS-B MULTI-PROVEEDOR)
    // =========================================================================
    public function getFlightData($icao)
    {
        $icao = strtolower(trim($icao));
        $cacheKey = "flight_live_{$icao}";

        if (Cache::has($cacheKey)) {
            return response()->json(Cache::get($cacheKey));
        }

        $debug = [];
        $providers = [
            'adsb.lol'       => "https://api.adsb.lol/v2/hex/{$icao}",
            'airplanes.live' => "https://api.airplanes.live/v2/hex/{$icao}",
            'adsb.fi'        => "https://opendata.adsb.fi/api/v2/icao/{$icao}",
        ];

        foreach ($providers as $name => $url) {
            try {
                $response = Http::withHeaders([
                    'User-Agent' => 'VorkutaFlightRadar/1.0',
                    'Accept'     => 'application/json',
                ])->timeout(5)->get($url);

                $debug[$name] = $response->status();

                if ($response->successful()) {
                    $ac = $response->json('ac.0') ?? $response->json('aircraft.0');

                    if (!empty($ac) && isset($ac['lat'], $ac['lon'])) {
                        $onGround = ($ac['alt_baro'] ?? '') === 'ground';
                        $altBaroMeters = is_numeric($ac['alt_baro'] ?? null) ? round($ac['alt_baro'] * 0.3048) : 0;
                        $altGeomMeters = is_numeric($ac['alt_geom'] ?? null) ? round($ac['alt_geom'] * 0.3048) : $altBaroMeters;
                        $speedMs = isset($ac['gs']) ? round($ac['gs'] * 0.514444, 2) : 0;
                        $vRateMs = isset($ac['baro_rate']) ? round($ac['baro_rate'] * 0.00508, 2) : 0;

                        $data = [
                            'time'   => time(),
                            'source' => $name,
                            'states' => [[
                                strtolower(trim($ac['hex'])),
                                trim($ac['flight'] ?? ''),
                                $ac['r'] ?? 'Live',
                                time(),
                                time(),
                                (float) $ac['lon'],
                                (float) $ac['lat'],
                                $altBaroMeters,
                                $onGround,
                                $speedMs,
                                (float) ($ac['track'] ?? 0),
                                $vRateMs,
                                null,
                                $altGeomMeters,
                                $ac['squawk'] ?? null,
                                false,
                                0
                            ]]
                        ];

                        $this->logAction('view_flight', "Viendo avión: $icao");
                        Cache::put($cacheKey, $data, 10);
                        return response()->json($data);
                    }
                }
            } catch (\Throwable $e) {
                $debug[$name] = $e->getMessage();
            }
        }

        return response()->json([
            'time'   => time(),
            'source' => 'none',
            'states' => [],
            'debug'  => $debug,
        ], 200);
    }

    // =========================================================================
    // 2. PREDICT DELAY (MOTOR DETERMINISTA + BD)
    // =========================================================================
    public function predictFlightDelay(Request $request, FlightPatternService $patternService)
    {
        $telemetry = $request->input('flight_data', []);
        $icao = $telemetry['icao24'] ?? 'unknown';

        try {
            $evaluation = $patternService->evaluateFlight($telemetry);

            if ($evaluation['success']) {
                DB::table('ai_logs')->insert([
                    'flight_icao'   => $icao,
                    'prediction'    => $evaluation['status'],
                    'probability'   => $evaluation['predicted_probability'],
                    'delay_minutes' => $evaluation['delay_minutes'],
                    'reason'        => $evaluation['explanation'],
                    'created_at'    => now()
                ]);

                return response()->json($evaluation);
            }

            return response()->json(['success' => false, 'error' => 'Evaluation failed']);

        } catch (\Exception $e) {
            \Log::error("Analysis Error: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // =========================================================================
    // OTRAS FUNCIONES
    // =========================================================================
    public function getAllFlights()
    {
        $cacheKey = 'global_hubs_flights_v2';

        if (Cache::has($cacheKey)) {
            return response()->json(Cache::get($cacheKey), 200);
        }

        // 1 petición por proveedor en paralelo (evita rate-limit 429)
        $targets = [
            'europe_west' => 'https://api.adsb.lol/v2/point/40.4/-3.7/250',        // España / Iberia / Vueling / Ryanair
            'europe_cent' => 'https://opendata.adsb.fi/api/v2/lat/50.1/lon/4.4/dist/250', // Londres / París / Frankfurt / KLM
            'us_east'     => 'https://api.airplanes.live/v2/point/40.7/-74.0/250', // Nueva York (Delta / American)
        ];

        $responses = Http::pool(fn ($pool) => [
            $pool->as('europe_west')->withHeaders(['User-Agent' => 'VorkutaFlightRadar/1.0', 'Accept' => 'application/json'])->timeout(6)->get($targets['europe_west']),
            $pool->as('europe_cent')->withHeaders(['User-Agent' => 'VorkutaFlightRadar/1.0', 'Accept' => 'application/json'])->timeout(6)->get($targets['europe_cent']),
            $pool->as('us_east')->withHeaders(['User-Agent' => 'VorkutaFlightRadar/1.0', 'Accept' => 'application/json'])->timeout(6)->get($targets['us_east']),
        ]);

        $seen = [];
        $states = [];
        $debug = [];

        foreach ($responses as $key => $res) {
            if ($res instanceof \Illuminate\Http\Client\Response) {
                $debug[$key] = $res->status();
                if ($res->successful()) {
                    $list = $res->json('ac') ?? $res->json('aircraft') ?? [];
                    foreach ($list as $ac) {
                        $hex = strtolower(trim($ac['hex'] ?? ''));
                        if (!$hex || isset($seen[$hex]) || !isset($ac['lat'], $ac['lon'])) continue;
                        $seen[$hex] = true;

                        $onGround = ($ac['alt_baro'] ?? '') === 'ground';
                        $altBaro = is_numeric($ac['alt_baro'] ?? null) ? round($ac['alt_baro'] * 0.3048) : 0;
                        $altGeom = is_numeric($ac['alt_geom'] ?? null) ? round($ac['alt_geom'] * 0.3048) : $altBaro;
                        $speedMs = isset($ac['gs']) ? round($ac['gs'] * 0.514444, 2) : 0;

                        $states[] = [
                            $hex,
                            trim($ac['flight'] ?? ''),
                            $ac['r'] ?? 'Live',
                            time(),
                            time(),
                            (float) $ac['lon'],
                            (float) $ac['lat'],
                            $altBaro,
                            $onGround,
                            $speedMs,
                            (float) ($ac['track'] ?? 0),
                            0,
                            null,
                            $altGeom,
                            $ac['squawk'] ?? null,
                            false,
                            0
                        ];
                    }
                }
            } else {
                $debug[$key] = 'connection_error';
            }
        }

        $payload = [
            'time'   => time(),
            'count'  => count($states),
            'states' => $states,
        ];

        if (!empty($states)) {
            Cache::put($cacheKey, $payload, 20);
        } else {
            $payload['debug'] = $debug;
        }

        $this->logAction('airlines_monitor', "Escaneo global: " . count($states) . " aviones");
        return response()->json($payload, 200);
    }

    public function getFlightsByArea(Request $request)
    {
        // Reutilizamos directamente el motor multi-proveedor optimizado de OpenSkyController
        return app(\App\Http\Controllers\OpenSkyController::class)->getStatesAll($request);
    }

    public function getNearbyFlights(Request $request)
    {
        $lat = (float) $request->input('lat');
        $lon = (float) $request->input('lon');
        $radiusKm = (float) $request->input('radius', 100);

        if (!$lat && !$lon) {
            return response()->json(['nearby_flights' => [], 'error' => 'Coordenadas inválidas'], 400);
        }

        // Convertimos km a millas náuticas (máx 250 NM que es el límite de las APIs)
        $radiusNm = (int) max(10, min(250, ceil($radiusKm / 1.852)));
        $gridLat = round($lat, 2);
        $gridLon = round($lon, 2);
        $cacheKey = "nearby_{$gridLat}_{$gridLon}_{$radiusNm}";

        if (Cache::has($cacheKey)) {
            return response()->json(Cache::get($cacheKey), 200);
        }

        $providers = [
            'adsb.lol'       => "https://api.adsb.lol/v2/point/{$lat}/{$lon}/{$radiusNm}",
            'airplanes.live' => "https://api.airplanes.live/v2/point/{$lat}/{$lon}/{$radiusNm}",
            'adsb.fi'        => "https://opendata.adsb.fi/api/v2/lat/{$lat}/lon/{$lon}/dist/{$radiusNm}",
        ];

        $nearbyFlights = [];
        $source = 'none';

        foreach ($providers as $name => $url) {
            try {
                $response = Http::withHeaders([
                    'User-Agent' => 'VorkutaFlightRadar/1.0',
                    'Accept'     => 'application/json',
                ])->timeout(5)->get($url);

                if ($response->successful()) {
                    $list = $response->json('ac') ?? $response->json('aircraft') ?? [];

                    foreach ($list as $ac) {
                        if (empty($ac['hex']) || !isset($ac['lat'], $ac['lon'])) continue;

                        $acLat = (float) $ac['lat'];
                        $acLon = (float) $ac['lon'];

                        // Fórmula de Haversine para distancia exacta en km
                        $earthRadius = 6371;
                        $dLat = deg2rad($acLat - $lat);
                        $dLon = deg2rad($acLon - $lon);
                        $a = sin($dLat / 2) * sin($dLat / 2) +
                             cos(deg2rad($lat)) * cos(deg2rad($acLat)) *
                             sin($dLon / 2) * sin($dLon / 2);
                        $distKm = $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));

                        if ($distKm > $radiusKm) continue;

                        $onGround = ($ac['alt_baro'] ?? '') === 'ground';
                        $altBaroMeters = is_numeric($ac['alt_baro'] ?? null) ? round($ac['alt_baro'] * 0.3048) : 0;
                        $altGeomMeters = is_numeric($ac['alt_geom'] ?? null) ? round($ac['alt_geom'] * 0.3048) : $altBaroMeters;
                        $speedMs = isset($ac['gs']) ? round($ac['gs'] * 0.514444, 2) : 0;
                        $vRateMs = isset($ac['baro_rate']) ? round($ac['baro_rate'] * 0.00508, 2) : 0;

                        $nearbyFlights[] = [
                            strtolower(trim($ac['hex'])),
                            trim($ac['flight'] ?? ''),
                            $ac['r'] ?? 'Live',
                            time(),
                            time(),
                            $acLon,
                            $acLat,
                            $altBaroMeters,
                            $onGround,
                            $speedMs,
                            (float) ($ac['track'] ?? 0),
                            $vRateMs,
                            null,
                            $altGeomMeters,
                            $ac['squawk'] ?? null,
                            false,
                            0,
                            round($distKm, 1) // Último elemento: distancia en km
                        ];
                    }

                    if (!empty($nearbyFlights)) {
                        $source = $name;
                        break;
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Ordenar del avión más cercano al más lejano
        usort($nearbyFlights, fn($a, $b) => end($a) <=> end($b));

        $payload = [
            'source' => $source,
            'count' => count($nearbyFlights),
            'nearby_flights' => array_slice($nearbyFlights, 0, 150),
        ];

        if (!empty($nearbyFlights)) {
            Cache::put($cacheKey, $payload, 10);
        }

        $this->logAction('nearby_scan', "Escaneo {$radiusKm}km ({$payload['count']} aviones)");
        return response()->json($payload, 200);
    }
}