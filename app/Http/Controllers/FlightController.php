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
        $username = config('services.opensky.username') ?? env('OPENSKY_USERNAME');
        $password = config('services.opensky.password') ?? env('OPENSKY_PASSWORD');

        $client = Http::timeout(10);
        if (!empty($username) && !empty($password)) {
            $client = $client->withBasicAuth($username, $password);
        }

        $r = $client->get('https://opensky-network.org/api/states/all');
        $this->logAction('map_load', "Carga inicial mapa");
        return response()->json($r->json() ?? ['states' => []]);
    }

    public function getFlightsByArea(Request $r)
    {
        $r->validate(['lamin' => 'required', 'lomin' => 'required', 'lamax' => 'required', 'lomax' => 'required']);

        $username = config('services.opensky.username') ?? env('OPENSKY_USERNAME');
        $password = config('services.opensky.password') ?? env('OPENSKY_PASSWORD');

        $client = Http::timeout(10);
        if (!empty($username) && !empty($password)) {
            $client = $client->withBasicAuth($username, $password);
        }

        $resp = $client->get('https://opensky-network.org/api/states/all', $r->all());
        $this->logAction('map_move', "Exploró zona");
        return response()->json($resp->json() ?? ['states' => []]);
    }

    public function getNearbyFlights(Request $r)
    {
        return response()->json(['msg' => 'ok']);
    }
}