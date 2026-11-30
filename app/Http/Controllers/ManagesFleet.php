<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

trait ManagesFleet
{
    private function driverList()
    {
        return DB::table('driver_profiles as d')->join('users as u', 'u.id', '=', 'd.user_id')
            ->leftJoin('fleet_assignments as f', 'f.active_driver', '=', 'd.user_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 'f.vehicle_id')
            ->orderBy('u.name')->get(['u.id', 'u.name', 'u.email', 'u.phone', 'u.active', 'd.license', 'd.license_expires', 'd.available', 'v.id as vehicle_id', 'v.plate', 'v.capacity', 'v.status as vehicle_status']);
    }

    private function fleetRules(?int $driver = null): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', 'max:254', Rule::unique('users', 'email')->ignore($driver)],
            'phone' => 'required|string|max:30',
            'license' => ['required', 'string', 'max:80', Rule::unique('driver_profiles', 'license')->ignore($driver, 'user_id')],
            'license_expires' => 'required|date_format:Y-m-d',
            'password' => ($driver ? 'nullable' : 'required').'|string|min:12|max:72',
        ];
    }

    public function registerDriver(Request $request)
    {
        $this->staff($request, 'admin');
        $input = $request->validate($this->fleetRules());
        DB::transaction(function () use ($input) {
            $id = DB::table('users')->insertGetId([
                'role' => 'driver', 'name' => $input['name'], 'email' => strtolower($input['email']),
                'phone' => $this->phone($input['phone']), 'password' => Hash::make($input['password']),
            ]);
            DB::table('driver_profiles')->insert(['user_id' => $id, 'license' => $input['license'], 'license_expires' => $input['license_expires']]);
        }, 3);
        return response()->json(['ok' => true], 201);
    }

    public function updateDriver(Request $request)
    {
        $staff = $this->staff($request, 'admin');
        $id = (int) $request->validate(['id' => 'required|integer|min:1'])['id'];
        $input = $request->validate($this->fleetRules($id) + ['active' => 'required|boolean', 'vehicle_id' => 'nullable|integer|min:1']);
        DB::transaction(function () use ($id, $input, $staff) {
            $driver = DB::table('driver_profiles')->where('user_id', $id)->lockForUpdate()->first();
            abort_unless($driver, 404, 'Driver not found.');
            $current = DB::table('fleet_assignments')->where('active_driver', $id)->first();
            $vehicleId = empty($input['vehicle_id']) ? null : (int) $input['vehicle_id'];
            if ($current?->vehicle_id != $vehicleId || !$input['active']) {
                abort_if(DB::table('bookings')->where('driver_id', $id)->whereIn('status', self::ACTIVE)->exists(), 409, 'Resolve active bookings before deactivating this driver or changing vehicles.');
            }
            if ($current?->vehicle_id != $vehicleId) {
                if ($vehicleId !== null) {
                    $vehicle = DB::table('vehicles')->lockForUpdate()->find($vehicleId);
                    abort_unless($vehicle && $vehicle->status === 'available', 422, 'Select an available vehicle.');
                    abort_if(DB::table('fleet_assignments')->where('active_vehicle', $vehicleId)->exists(), 409, 'Unassign this vehicle from its current driver first.');
                }
                if ($current) {
                    DB::table('fleet_assignments')->where('id', $current->id)->update(['ended_at' => now()]);
                }
                if ($vehicleId !== null) {
                    DB::table('fleet_assignments')->insert(['driver_id' => $id, 'vehicle_id' => $vehicleId, 'assigned_by' => $staff->id, 'assigned_at' => now()]);
                }
            }
            $user = DB::table('users')->lockForUpdate()->find($id);
            $account = ['name' => $input['name'], 'email' => strtolower($input['email']), 'phone' => $this->phone($input['phone']), 'active' => $input['active']];
            if (!empty($input['password'])) {
                $account['password'] = Hash::make($input['password']);
            }
            if (!empty($input['password']) || (bool) $input['active'] !== (bool) $user->active) {
                $account['session_version'] = $user->session_version + 1;
            }
            DB::table('users')->where('id', $id)->update($account);
            DB::table('driver_profiles')->where('user_id', $id)->update(['license' => $input['license'], 'license_expires' => $input['license_expires']]);
        }, 3);
        return ['ok' => true];
    }

    public function saveVehicle(Request $request)
    {
        $this->staff($request, 'admin');
        $input = $request->validate([
            'id' => 'nullable|integer|min:1', 'plate' => 'required|string|max:24',
            'model' => 'required|string|max:120', 'color' => 'required|string|max:60',
            'capacity' => 'required|integer|between:1,12', 'status' => ['nullable', Rule::in(['available', 'maintenance', 'inactive'])],
        ]);
        $id = $input['id'] ?? null;
        unset($input['id']);
        $input['plate'] = strtoupper(preg_replace('/\s+/', ' ', $input['plate']));
        $input['status'] ??= 'available';
        DB::transaction(function () use ($id, $input) {
            if (!$id) {
                DB::table('vehicles')->insert($input);
                return;
            }
            $vehicle = DB::table('vehicles')->lockForUpdate()->find($id);
            abort_unless($vehicle, 404, 'Vehicle not found.');
            if ($input['status'] !== 'available' || $vehicle->plate !== $input['plate'] || (int) $input['capacity'] < $vehicle->capacity) {
                abort_if(DB::table('bookings')->where('vehicle_id', $id)->whereIn('status', self::ACTIVE)->exists(), 409, 'Resolve this vehicle’s active bookings first.');
            }
            DB::table('vehicles')->where('id', $id)->update($input);
        }, 3);
        return ['ok' => true];
    }

    public function assign(Request $request)
    {
        $staff = $this->staff($request, 'admin');
        $input = $request->validate(['id' => 'required|integer|min:1', 'driver_id' => 'required|integer|min:1']);
        DB::transaction(function () use ($input, $staff) {
            $driver = DB::table('driver_profiles')->where('user_id', $input['driver_id'])->lockForUpdate()->first();
            $user = $driver ? DB::table('users')->find($driver->user_id) : null;
            abort_unless($driver && $user?->active && $driver->available && $driver->license_expires >= today()->toDateString(), 422, 'Choose an available driver with a current license.');
            $fleet = DB::table('fleet_assignments')->where('active_driver', $driver->user_id)->first();
            $vehicle = $fleet ? DB::table('vehicles')->lockForUpdate()->find($fleet->vehicle_id) : null;
            abort_unless($vehicle && $vehicle->status === 'available', 422, 'Assign an available vehicle to the driver first.');
            $trip = $this->lockBooking($input['id']);
            abort_unless(in_array($trip->status, self::CANCELLABLE, true), 409, 'This trip can no longer be reassigned.');
            abort_if($trip->driver_id == $driver->user_id && $trip->status !== 'requested', 409, 'This driver already has the booking.');
            abort_if($trip->passengers > $vehicle->capacity, 422, 'The vehicle does not have enough passenger seats.');
            $pickup = \Illuminate\Support\Carbon::parse($trip->pickup_at)->max(now());
            $conflict = DB::table('bookings')->where('id', '!=', $trip->id)->whereIn('status', self::ACTIVE)
                ->where(fn ($q) => $q->where('driver_id', $driver->user_id)->orWhere('vehicle_id', $vehicle->id))
                ->where(fn ($q) => $q->whereBetween('pickup_at', [$pickup->copy()->subMinutes(59), $pickup->copy()->addMinutes(59)])
                    ->orWhere(fn ($q) => $q->where('pickup_at', '<', $pickup)->whereIn('status', [...self::PICKUP, 'in_progress'])->whereRaw('? <= ?', [$pickup->toDateTimeString(), now()->addHour()->toDateTimeString()])))
                ->exists();
            abort_if($conflict, 409, 'The driver or vehicle has another active booking near this pickup time.');
            $fields = ['status' => 'assigned', 'driver_id' => $driver->user_id, 'vehicle_id' => $vehicle->id,
                'vehicle_plate' => $vehicle->plate, 'vehicle_model' => $vehicle->model, 'vehicle_color' => $vehicle->color,
                'latitude' => null, 'longitude' => null, 'location_at' => null, 'fare' => null];
            $this->change($trip->id, $fields, $staff->id, $user->name.' (#'.$driver->user_id.') · '.$vehicle->plate);
        }, 3);
        return ['ok' => true];
    }
}
