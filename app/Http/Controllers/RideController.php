<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class RideController
{
    use ManagesFleet, ManagesReports;

    private const PICKUP = ['confirmed', 'on_way', 'nearby', 'arrived'];
    private const CANCELLABLE = ['requested', 'assigned', ...self::PICKUP];
    private const ACTIVE = ['assigned', ...self::PICKUP, 'in_progress'];
    private const TRANSITIONS = [
        'assigned' => ['confirmed', 'requested'],
        'confirmed' => ['on_way'],
        'on_way' => ['nearby', 'arrived'],
        'nearby' => ['arrived'],
        'arrived' => ['in_progress', 'no_show'],
    ];

    public function session(Request $request)
    {
        return response()->json(['csrf' => $request->session()->token()])->header('Cache-Control', 'no-store');
    }

    public function login(Request $request)
    {
        $input = $request->validate(['email' => 'required|email|max:254', 'password' => 'required|string|max:72']);
        $user = DB::table('users')->where('email', strtolower($input['email']))->first();
        if (!$user || !Hash::check($input['password'], $user->password) || !$user->active) {
            throw ValidationException::withMessages(['email' => 'Email or password is incorrect.']);
        }
        $request->session()->regenerate();
        $request->session()->put(['staff' => $user->id, 'staff_version' => $user->session_version]);
        return $this->session($request);
    }

    public function logout(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return $this->session($request);
    }

    private function staff(Request $request, ?string $role = null): object
    {
        $user = DB::table('users')->find($request->session()->get('staff'));
        abort_unless($user && $user->active && $user->session_version == $request->session()->get('staff_version'), 401, 'Sign in to the staff portal.');
        abort_if($role && $user->role !== $role, 403, 'This action is restricted.');
        return $user;
    }

    private function phone(string $number): string
    {
        $number = preg_replace('/[\s().-]+/', '', $number);
        if (preg_match('/^07\d{8}$/D', $number)) {
            return '+250'.substr($number, 1);
        }
        if (preg_match('/^2507\d{8}$/D', $number)) {
            return '+'.$number;
        }
        if (!preg_match('/^\+[1-9]\d{7,14}$/D', $number)) {
            throw ValidationException::withMessages(['phone' => 'Enter a Rwandan mobile number or an international number with its country code.']);
        }
        return $number;
    }

    public function profile(Request $request)
    {
        $user = $this->staff($request);
        $input = $request->validate(['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:30', 'photo' => 'nullable|string|max:1010000']);
        $input['phone'] = empty($input['phone']) ? null : $this->phone($input['phone']);
        abort_if($user->role === 'driver' && !$input['phone'], 422, 'Drivers need a contact number.');
        if (!empty($input['photo'])) {
            $parts = explode(',', $input['photo'], 2);
            $bytes = base64_decode($parts[1] ?? '', true);
            $info = $bytes ? @getimagesizefromstring($bytes) : false;
            abort_unless($info && strlen($bytes) <= 750000 && $info[0] <= 6000 && $info[1] <= 6000
                && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true), 422, 'Choose a valid JPEG, PNG, or WebP photo under 750 KB.');
            $input['photo'] = 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
        } else {
            unset($input['photo']);
        }
        DB::table('users')->where('id', $user->id)->update($input);
        return ['ok' => true];
    }

    public function password(Request $request)
    {
        $user = $this->staff($request);
        $input = $request->validate(['current' => 'required|string|max:72', 'password' => 'required|string|min:12|max:72|different:current']);
        abort_unless(Hash::check($input['current'], $user->password), 422, 'Current password is incorrect.');
        $next = $user->session_version + 1;
        $changed = DB::table('users')->where('id', $user->id)->where('session_version', $user->session_version)
            ->update(['password' => Hash::make($input['password']), 'session_version' => $next]);
        abort_unless($changed, 409, 'The password changed in another session. Sign in again.');
        $request->session()->regenerate();
        $request->session()->put('staff_version', $next);
        return $this->session($request);
    }

    public function book(Request $request)
    {
        return $this->createBooking($request, null);
    }

    public function staffBook(Request $request)
    {
        return $this->createBooking($request, $this->staff($request, 'admin')->id);
    }

    private function createBooking(Request $request, ?int $actor)
    {
        $input = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'required|string|max:30',
            'pickup' => 'required|string|max:200',
            'destination' => 'required|string|max:200|different:pickup',
            'pickup_at' => 'nullable|date_format:Y-m-d\TH:i|after:now',
            'passengers' => 'required|integer|between:1,12',
            'notes' => 'nullable|string|max:500',
        ]);
        $input['phone'] = $this->phone($input['phone']);
        $input['immediate'] = empty($input['pickup_at']);
        $input['pickup_at'] = $input['immediate'] ? now()->toDateTimeString() : str_replace('T', ' ', $input['pickup_at']).':00';
        $input['code'] = 'RR-'.strtoupper(bin2hex(random_bytes(8)));
        $input['created_at'] = $input['updated_at'] = now();
        DB::transaction(function () use ($input, $actor) {
            $id = DB::table('bookings')->insertGetId($input);
            $this->event($id, 'requested', $actor);
        }, 3);
        return response()->json(['code' => $input['code']], 201);
    }

    private function passengerBooking(Request $request, bool $lock = false): object
    {
        $input = $request->validate(['code' => 'required|string|max:24', 'phone' => 'required|string|max:30']);
        $key = 'lookup-failures:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, 12), 429, 'Too many unsuccessful lookups. Try again in a few minutes.');
        $query = DB::table('bookings')->where('code', strtoupper($input['code']))->where('phone', $this->phone($input['phone']));
        $trip = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$trip) {
            RateLimiter::hit($key, 300);
            abort(404, 'No booking matches that code and phone number.');
        }
        return $trip;
    }

    public function trip(Request $request)
    {
        $booking = $this->passengerBooking($request);
        $trip = $this->tripQuery()->where('b.id', $booking->id)->first();
        if (!in_array($trip->status, [...self::PICKUP, 'in_progress', 'completed'], true)) {
            $trip->driver_name = $trip->plate = $trip->vehicle_model = $trip->vehicle_color = null;
        }
        if (!in_array($trip->status, [...self::PICKUP, 'in_progress'], true)) {
            $trip->driver_phone = null;
        }
        if (!in_array($trip->status, self::PICKUP, true)) {
            $trip->latitude = $trip->longitude = $trip->location_at = null;
        }
        $trip->events = DB::table('trip_events')->where('booking_id', $booking->id)
            ->whereIn('status', ['requested', ...self::PICKUP, 'in_progress', 'completed', 'cancelled', 'no_show'])
            ->orderBy('id')->get(['id', 'status', 'created_at']);
        unset($trip->id, $trip->phone, $trip->driver_id, $trip->vehicle_id, $trip->reference);
        return response()->json($trip)->header('Cache-Control', 'no-store');
    }

    public function cancelTrip(Request $request)
    {
        DB::transaction(function () use ($request) {
            $trip = $this->passengerBooking($request, true);
            $this->cancel($trip, null, 'Cancelled by passenger');
        }, 3);
        return ['ok' => true];
    }

    public function adminCancel(Request $request)
    {
        $staff = $this->staff($request, 'admin');
        $input = $request->validate(['id' => 'required|integer|min:1', 'note' => 'required|string|max:500']);
        DB::transaction(fn () => $this->cancel($this->lockBooking($input['id']), $staff->id, $input['note']), 3);
        return ['ok' => true];
    }

    private function cancel(object $trip, ?int $actor, string $note): void
    {
        abort_unless(in_array($trip->status, self::CANCELLABLE, true), 409, 'This booking can no longer be cancelled.');
        $this->change($trip->id, ['status' => 'cancelled'], $actor, $note);
    }

    private function tripQuery()
    {
        return DB::table('bookings as b')->leftJoin('users as u', 'u.id', '=', 'b.driver_id')
            ->leftJoin('payments as p', 'p.booking_id', '=', 'b.id')
            ->select('b.*', 'b.vehicle_plate as plate', 'u.name as driver_name', 'u.phone as driver_phone', 'p.received', 'p.method', 'p.reference');
    }

    public function dashboard(Request $request)
    {
        $staff = $this->staff($request);
        $admin = $staff->role === 'admin';
        $query = $this->tripQuery();
        if (!$admin) {
            $query->where('b.driver_id', $staff->id);
        }
        $trips = $query->orderByRaw("CASE WHEN b.status = 'requested' THEN 0 WHEN b.status IN ('completed','cancelled','no_show') THEN 2 ELSE 1 END")
            ->orderBy('b.pickup_at')->orderByDesc('b.id')->get();
        $events = DB::table('trip_events')->whereIntegerInRaw('booking_id', $trips->pluck('id')->all())->orderBy('id')->get()->groupBy('booking_id');
        foreach ($trips as $trip) {
            $trip->events = $events->get($trip->id, []);
        }
        $user = array_intersect_key((array) $staff, array_flip(['id', 'name', 'email', 'role', 'photo', 'phone']));
        if (!$admin) {
            $user['available'] = (bool) DB::table('driver_profiles')->where('user_id', $staff->id)->value('available');
            return response()->json(compact('user', 'trips'))->header('Cache-Control', 'no-store');
        }
        $date = today()->toDateString();
        $metrics = [
            'requested' => DB::table('bookings')->whereDate('created_at', $date)->count(),
            'pickups' => DB::table('bookings')->whereDate('pickup_at', $date)->count(),
            'completed' => DB::table('bookings')->whereDate('completed_at', $date)->count(),
            'unassigned' => DB::table('bookings')->where('status', 'requested')->count(),
        ];
        $drivers = $this->driverList();
        $vehicles = DB::table('vehicles')->orderBy('plate')->get();
        return response()->json(compact('user', 'trips', 'drivers', 'vehicles', 'metrics'))->header('Cache-Control', 'no-store');
    }

    private function lockBooking(int $id): object
    {
        $trip = DB::table('bookings')->lockForUpdate()->find($id);
        abort_unless($trip, 404, 'Booking not found.');
        return $trip;
    }

    private function event(int $id, string $status, ?int $actor, ?string $note = null): void
    {
        DB::table('trip_events')->insert(['booking_id' => $id, 'actor_id' => $actor, 'status' => $status, 'note' => $note, 'created_at' => now()]);
    }

    private function change(int $id, array $fields, ?int $actor, ?string $note = null): void
    {
        DB::table('bookings')->where('id', $id)->update($fields + ['updated_at' => now()]);
        if (isset($fields['status'])) {
            $this->event($id, $fields['status'], $actor, $note);
        }
    }

    private function driverAction(Request $request, array $rules, callable $handler): array
    {
        $staff = $this->staff($request, 'driver');
        $input = $request->validate(['id' => 'required|integer|min:1'] + $rules);
        DB::transaction(function () use ($staff, $input, $handler) {
            DB::table('driver_profiles')->where('user_id', $staff->id)->lockForUpdate()->first(['user_id']);
            $trip = $this->lockBooking($input['id']);
            abort_unless($trip->driver_id == $staff->id, 404, 'Booking not found.');
            $handler($trip, $input, $staff->id);
        }, 3);
        return ['ok' => true];
    }

    public function driverStatus(Request $request)
    {
        return $this->driverAction($request, ['status' => 'required|string|max:24', 'note' => 'nullable|string|max:500'], function ($trip, $input, $actor) {
            $next = $input['status'];
            abort_unless(in_array($next, self::TRANSITIONS[$trip->status] ?? [], true), 409, 'Refresh. The trip has changed.');
            abort_if(in_array($next, ['requested', 'no_show'], true) && empty($input['note']), 422, 'Enter a reason.');
            if ($next === 'in_progress') {
                $other = DB::table('bookings')->where('driver_id', $actor)->where('id', '!=', $trip->id)->where('status', 'in_progress')->exists();
                abort_if($other, 409, 'Complete your other trip before starting this one.');
            }
            $fields = ['status' => $next];
            if ($next === 'requested') {
                $fields += ['driver_id' => null, 'vehicle_id' => null, 'vehicle_plate' => null, 'vehicle_model' => null, 'vehicle_color' => null];
            }
            $this->change($trip->id, $fields, $actor, $input['note'] ?? null);
        });
    }

    public function driverLocation(Request $request)
    {
        return $this->driverAction($request, ['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180'], function ($trip, $input, $actor) {
            abort_unless(in_array($trip->status, self::PICKUP, true), 409, 'Location sharing is available during pickup.');
            $this->change($trip->id, ['latitude' => $input['latitude'], 'longitude' => $input['longitude'], 'location_at' => now()], $actor);
        });
    }

    public function driverIncident(Request $request)
    {
        return $this->driverAction($request, ['note' => 'required|string|max:500'], function ($trip, $input, $actor) {
            abort_unless(in_array($trip->status, self::ACTIVE, true), 409, 'Only active trips can receive an incident report.');
            $this->event($trip->id, 'incident', $actor, $input['note']);
        });
    }

    public function driverFare(Request $request)
    {
        return $this->driverAction($request, ['fare' => 'required|integer|between:0,100000000'], function ($trip, $input, $actor) {
            abort_unless(in_array($trip->status, self::PICKUP, true), 409, 'The fare can be recorded during pickup or when completing the trip.');
            $this->change($trip->id, ['fare' => $input['fare']], $actor);
            $this->event($trip->id, 'fare_recorded', $actor, 'Agreed fare: '.$input['fare'].' RWF');
        });
    }

    public function availability(Request $request)
    {
        $staff = $this->staff($request, 'driver');
        $input = $request->validate(['available' => 'required|boolean']);
        DB::table('driver_profiles')->where('user_id', $staff->id)->update($input);
        return ['ok' => true];
    }
}
