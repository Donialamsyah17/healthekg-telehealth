<?php

use App\Http\Controllers\EkgController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| HealthEKG Telehealth - Route API (perangkat ESP32 & polling realtime)
|--------------------------------------------------------------------------
| Jalur ini TANPA session/CSRF (machine-to-machine) dan dilindungi throttle
| agar tidak bisa disalahgunakan. Grup "api" otomatis berprefiks /api.
|
| ESP32   : POST /api/ekg/ingest   (device_code, raw_ecg[], bpm, sampling_rate, lead_off)
| Browser : GET  /api/ekg/latest   (payload terakhir dari cache, TTL 60 detik)
*/

Route::prefix('ekg')->group(function () {
    Route::post('/ingest', [EkgController::class, 'ingest'])
        ->middleware('throttle:1200,1')
        ->name('api.ekg.ingest');

    Route::get('/latest', [EkgController::class, 'latest'])
        ->middleware('throttle:1200,1')
        ->name('api.ekg.latest');
});

// Alias rute v1 sesuai permintaan frontend dashboard (widget admin & partial grafik)
Route::prefix('v1/ekg')->group(function () {
    Route::post('/ingest', [EkgController::class, 'ingest'])
        ->middleware('throttle:1200,1');

    Route::get('/latest', [EkgController::class, 'latest'])
        ->middleware('throttle:1200,1');
});
