<?php
use App\Http\Controllers\RideController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $index = public_path('ui/index.html');
    abort_unless(is_file($index), 503, 'The React build is missing.');
    return response(str_replace('./assets/', './ui/assets/', file_get_contents($index)));
});

Route::prefix('api')->controller(RideController::class)->group(function () {
    Route::get('session', 'session');
    Route::post('login', 'login')->middleware('throttle:8,1');
    Route::post('logout', 'logout');
    Route::post('book', 'book')->middleware('throttle:12,1');
    Route::post('trip', 'trip')->middleware('throttle:90,1');
    Route::post('trip/cancel', 'cancelTrip')->middleware('throttle:15,1');
    Route::get('dashboard', 'dashboard');
    Route::get('reports', 'reports');
    Route::post('profile', 'profile');
    Route::post('password', 'password')->middleware('throttle:8,1');
    Route::post('book/staff', 'staffBook');
    Route::post('admin/assign', 'assign');
    Route::post('admin/cancel', 'adminCancel');
    Route::post('admin/driver', 'registerDriver');
    Route::post('admin/driver/update', 'updateDriver');
    Route::post('admin/vehicle', 'saveVehicle');
    Route::post('admin/payment', 'correctPayment');
    Route::post('admin/report/review', 'reviewReport');
    Route::post('driver/status', 'driverStatus');
    Route::post('driver/location', 'driverLocation');
    Route::post('driver/incident', 'driverIncident');
    Route::post('driver/fare', 'driverFare');
    Route::post('driver/complete', 'complete');
    Route::post('driver/report', 'submitReport');
    Route::post('driver/availability', 'availability');
});
