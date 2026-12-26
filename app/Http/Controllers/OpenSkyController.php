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

            // Redondeamos a cuadrículas de 0.5° para reutilizar caché al mover el mapa
            $gridLat = round((($lamin + $lamax) / 2) * 2) / 2;
            $gridLon = round((($lomin + $lomax) / 2) * 2) / 2;
            $radiusNm = 250; // Máximo de la API para cubrir bien al moverte

            $rawCacheKey = "adsb_raw_{$gridLat}_{$gridLon}";
            $cachedRaw = Cache::get($rawCacheKey);

            $aircraftList = [];
            $source = 'cache';

            if ($cachedRaw) {
                $aircraftList = $cachedRaw['list'];
                $source = $cachedRaw['source'] . ' (cache)';
            } else {
                $providers = [
                    'adsb.lol'       => "https://api.adsb.lol/v2/point/{$gridLat}/{$gridLon}/{$radiusNm}",
                    'airplanes.live' => "https://api.airplanes.live/v2/point/{$gridLat}/{$gridLon}/{$radiusNm}",
                    'adsb.fi'        => "https://opendata.adsb.fi/api/v2/lat/{$gridLat}/lon/{$gridLon}/dist/{$radiusNm}",
                ];

                foreach ($providers as $name => $url) {
                    try {
                        $response = Http::withHeaders([
                            'User-Agent' => 'VorkutaFlightRadar/1.0',
                            'Accept'     => 'application/json',
                        ])->timeout(4)->get($url);

                        if ($response->successful()) {
                            $list = $response->json('ac') ?? $response->json('aircraft') ?? [];
                            if (!empty($list)) {
                                $aircraftList = $list;
                                $source = $name;
                                // Guardamos 12 segundos en caché para toda esta zona
                                Cache::put($rawCacheKey, ['list' => $list, 'source' => $name], 12);
                                break;
                            }
                        }
                    } catch (\Throwable $e) {}
                }
            }

            // Recortamos en memoria (instantáneo) al bounding box exacto de tu pantalla
            $states = [];
            foreach ($aircraftList as $ac) {
                if (empty($ac['hex']) || !isset($ac['lat'], $ac['lon'])) continue;

                $lat = (float) $ac['lat'];
                $lon = (float) $ac['lon'];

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

                if (count($states) >= 400) break; // Hasta 400 aviones en pantalla
            }

            return response()->json([
                'time'   => time(),
                'source' => $source,
                'states' => $states,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json(['time' => time(), 'source' => 'error', 'states' => []], 200);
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