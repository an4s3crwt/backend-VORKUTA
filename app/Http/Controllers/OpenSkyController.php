<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;

class OpenSkyController extends Controller
{
    protected function getFirebaseAuth()
    {
        return app('firebase.auth');
    }

    public function validateFirebaseUid(Request $request)
    {
        $uid = $request->input('uid');
        try {
            $user = $this->getFirebaseAuth()->getUser($uid);
            return response()->json(['user' => $user], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'User not found'], 404);
        }
    }

   public function getStatesAll(Request $request)
    {
        try {
            $lamin = (float) $request->input('lamin', 36.0);
            $lamax = (float) $request->input('lamax', 44.0);
            $lomin = (float) $request->input('lomin', -9.0);
            $lomax = (float) $request->input('lomax', 3.0);

            $params = [
                'lamin' => round($lamin, 2),
                'lamax' => round($lamax, 2),
                'lomin' => round($lomin, 2),
                'lomax' => round($lomax, 2),
            ];

            $cacheKey = 'flights_live_' . md5(json_encode($params));

            if (Cache::has($cacheKey)) {
                return response()->json(Cache::get($cacheKey), 200);
            }

            $states = [];
            $source = 'none';

            // =========================================================
            // 1. FUENTE PRINCIPAL: OpenSky Network
            // =========================================================
            try {
                $username = config('services.opensky.username') ?? env('OPENSKY_USERNAME');
                $password = config('services.opensky.password') ?? env('OPENSKY_PASSWORD');

                $client = Http::timeout(4); // Timeout corto para no hacer esperar al usuario si bloquea
                if (!empty($username) && !empty($password)) {
                    $client = $client->withBasicAuth($username, $password);
                }

                $response = $client->get('https://opensky-network.org/api/states/all', $params);

                if ($response->successful()) {
                    $data = $response->json();
                    if (!empty($data['states']) && is_array($data['states'])) {
                        $states = collect($data['states'])
                            ->filter(fn ($f) => !empty($f[0]) && isset($f[5], $f[6]) && $f[5] !== null && $f[6] !== null)
                            ->take(300)
                            ->values()
                            ->all();

                        if (!empty($states)) {
                            $source = 'opensky';
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("OpenSky fallback triggered: " . $e->getMessage());
            }

            // =========================================================
            // 2. FALLBACK REAL: Airplanes.live (ADS-B en tiempo real)
            // =========================================================
            if (empty($states)) {
                $centerLat = round(($lamin + $lamax) / 2, 2);
                $centerLon = round(($lomin + $lomax) / 2, 2);
                $radiusNm  = 250;

                $fallbackResponse = Http::timeout(8)
                    ->get("https://api.airplanes.live/v2/point/{$centerLat}/{$centerLon}/{$radiusNm}");

                if ($fallbackResponse->successful()) {
                    $aircraftList = $fallbackResponse->json('ac', []);

                    foreach ($aircraftList as $ac) {
                        if (empty($ac['hex']) || !isset($ac['lat'], $ac['lon'])) {
                            continue;
                        }

                        $onGround = ($ac['alt_baro'] ?? '') === 'ground';
                        $altBaroMeters = is_numeric($ac['alt_baro'] ?? null) ? round($ac['alt_baro'] * 0.3048) : 0;
                        $altGeomMeters = is_numeric($ac['alt_geom'] ?? null) ? round($ac['alt_geom'] * 0.3048) : $altBaroMeters;
                        $speedMs = isset($ac['gs']) ? round($ac['gs'] * 0.514444, 2) : 0;
                        $vRateMs = isset($ac['baro_rate']) ? round($ac['baro_rate'] * 0.00508, 2) : 0;

                        $states[] = [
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
                        ];
                    }

                    if (!empty($states)) {
                        $source = 'airplanes.live';
                    }
                }
            }

            $payload = [
                'time'   => time(),
                'source' => $source,
                'states' => array_slice($states, 0, 300),
            ];

            if (!empty($states)) {
                Cache::put($cacheKey, $payload, 10);
            }

            return response()->json($payload, 200);

        } catch (\Throwable $e) {
            Log::error("Error fetching live flights: " . $e->getMessage());
            return response()->json([
                'time'   => time(),
                'source' => 'error',
                'states' => []
            ], 200);
        }
    }

    public function fetchLiveData(Request $request)
    {
        return $this->getStatesAll($request);
    }

    public function scanLiveData(Request $request)
    {
        return $this->getStatesAll($request);
    }
}