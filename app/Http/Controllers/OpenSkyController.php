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

            $centerLat = round(($lamin + $lamax) / 2, 2);
            $centerLon = round(($lomin + $lomax) / 2, 2);

            // 1. Radio dinámico según el zoom del mapa (1 grado ≈ 60 millas náuticas)
            $latDiffNm = abs($lamax - $lamin) * 60;
            $lonDiffNm = abs($lomax - $lomin) * 60 * cos(deg2rad($centerLat));
            $halfDiagonalNm = sqrt(pow($latDiffNm / 2, 2) + pow($lonDiffNm / 2, 2));

            // Mínimo 20 NM, máximo 250 NM (límite de la API)
            $radiusNm = (int) max(20, min(250, ceil($halfDiagonalNm)));

            // Clave de caché que incluye el radio para no mezclar niveles de zoom
            $cacheKey = "flights_live_{$centerLat}_{$centerLon}_{$radiusNm}";

            if (Cache::has($cacheKey)) {
                return response()->json(Cache::get($cacheKey), 200);
            }

            $states = [];
            $source = 'none';
            $debug  = [];

            $providers = [
                'adsb.lol'       => "https://api.adsb.lol/v2/point/{$centerLat}/{$centerLon}/{$radiusNm}",
                'airplanes.live' => "https://api.airplanes.live/v2/point/{$centerLat}/{$centerLon}/{$radiusNm}",
                'adsb.fi'        => "https://opendata.adsb.fi/api/v2/lat/{$centerLat}/lon/{$centerLon}/dist/{$radiusNm}",
            ];

            foreach ($providers as $name => $url) {
                try {
                    $response = Http::withHeaders([
                        'User-Agent' => 'VorkutaFlightRadar/1.0 (https://backend-vorkuta.onrender.com)',
                        'Accept'     => 'application/json',
                    ])->timeout(6)->get($url);

                    $debug[$name] = $response->status();

                    if ($response->successful()) {
                        $aircraftList = $response->json('ac') ?? $response->json('aircraft') ?? [];

                        foreach ($aircraftList as $ac) {
                            if (empty($ac['hex']) || !isset($ac['lat'], $ac['lon'])) {
                                continue;
                            }

                            $lat = (float) $ac['lat'];
                            $lon = (float) $ac['lon'];

                            // 2. Filtro estricto: solo aviones dentro del bounding box visible
                            if ($lat < $lamin || $lat > $lamax || $lon < $lomin || $lon > $lomax) {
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
                                $lon,
                                $lat,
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
                            $source = $name;
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    $debug[$name] = $e->getMessage();
                }
            }

            $payload = [
                'time'   => time(),
                'source' => $source,
                'states' => array_slice($states, 0, 150), // Límite para no saturar el mapa
            ];

            if (!empty($states)) {
                Cache::put($cacheKey, $payload, 10);
            } else {
                $payload['debug'] = $debug;
            }

            return response()->json($payload, 200);

        } catch (\Throwable $e) {
            Log::error("Error fetching live flights: " . $e->getMessage());
            return response()->json([
                'time'   => time(),
                'source' => 'error',
                'states' => [],
                'debug'  => $e->getMessage()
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