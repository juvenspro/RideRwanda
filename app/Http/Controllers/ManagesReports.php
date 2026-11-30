<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

trait ManagesReports
{
    private function paymentRules(): array
    {
        return [
            'fare' => 'required|integer|between:0,100000000',
            'received' => 'required|integer|min:0|lte:fare',
            'method' => ['nullable', Rule::in(['cash', 'mtn', 'airtel'])],
            'reference' => 'nullable|string|max:120',
        ];
    }

    private function recordPayment(object $trip, array $input, int $actor): void
    {
        $received = (int) $input['received'];
        abort_if($received > 0 && empty($input['method']), 422, 'Choose a payment method.');
        DB::table('payments')->updateOrInsert(['booking_id' => $trip->id], [
            'received' => $received, 'method' => $received ? $input['method'] : null,
            'reference' => $received ? ($input['reference'] ?? null) : null, 'recorded_by' => $actor, 'updated_at' => now(),
        ]);
    }

    public function complete(Request $request)
    {
        return $this->driverAction($request, $this->paymentRules(), function ($trip, $input, $actor) {
            abort_unless($trip->status === 'in_progress', 409, 'The trip must be in progress.');
            $this->recordPayment($trip, $input, $actor);
            $this->change($trip->id, ['status' => 'completed', 'fare' => $input['fare'], 'completed_at' => now()], $actor);
            // A newly completed trip changes a previously submitted daily total.
            DB::table('daily_reports')->where('driver_id', $actor)->where('report_date', today()->toDateString())
                ->update(['reviewed_at' => null, 'reviewed_by' => null]);
        });
    }

    public function correctPayment(Request $request)
    {
        $staff = $this->staff($request, 'admin');
        $input = $request->validate($this->paymentRules() + ['id' => 'required|integer|min:1', 'note' => 'required|string|max:355']);
        DB::transaction(function () use ($input, $staff) {
            $driver = DB::table('bookings')->where('id', $input['id'])->value('driver_id');
            DB::table('driver_profiles')->where('user_id', $driver)->lockForUpdate()->first();
            $trip = $this->lockBooking($input['id']);
            abort_unless($trip->status === 'completed', 409, 'Only completed trips have payments to correct.');
            $previous = DB::table('payments')->where('booking_id', $trip->id)->first();
            $this->recordPayment($trip, $input, $staff->id);
            $this->change($trip->id, ['fare' => $input['fare']], $staff->id);
            $details = sprintf('Fare %s → %s RWF; received %s → %s RWF; method %s → %s. ',
                $trip->fare, $input['fare'], $previous?->received ?? 0, $input['received'], $previous?->method ?? 'none', $input['received'] > 0 ? ($input['method'] ?? 'none') : 'none');
            $this->event($trip->id, 'payment_corrected', $staff->id, $details.$input['note']);
            DB::table('daily_reports')->where('driver_id', $trip->driver_id)->where('report_date', substr($trip->completed_at, 0, 10))
                ->update(['reviewed_at' => null, 'reviewed_by' => null]);
        }, 3);
        return ['ok' => true];
    }

    private function reportTotals(string $date, ?int $driver, ?int $vehicle = null): array
    {
        $totals = DB::table('bookings as b')->leftJoin('payments as p', 'p.booking_id', '=', 'b.id')
            ->where('b.status', 'completed')->whereDate('b.completed_at', $date)
            ->when($driver, fn ($q) => $q->where('b.driver_id', $driver))
            ->when($vehicle, fn ($q) => $q->where('b.vehicle_id', $vehicle))
            ->selectRaw('COUNT(*) as completed, COALESCE(SUM(b.fare),0) as fares, COALESCE(SUM(p.received),0) as received')
            ->first();
        return array_map('intval', (array) $totals);
    }

    public function reports(Request $request)
    {
        $staff = $this->staff($request);
        $input = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today', 'driver' => 'nullable|integer|min:1', 'vehicle' => 'nullable|integer|min:1']);
        $date = $input['date'];
        $driver = $staff->role === 'driver' ? $staff->id : ($input['driver'] ?? null);
        $vehicle = $staff->role === 'admin' ? ($input['vehicle'] ?? null) : null;
        $trips = $this->tripQuery()->when($vehicle, fn ($q) => $q->where('b.vehicle_id', $vehicle))->when($driver, fn ($q) => $q->where('b.driver_id', $driver))
            ->where(fn ($q) => $q->whereDate('b.pickup_at', $date)->orWhereDate('b.created_at', $date)->orWhereDate('b.completed_at', $date))
            ->orderBy('b.pickup_at')->get();
        $submissions = DB::table('daily_reports as r')->join('users as u', 'u.id', '=', 'r.driver_id')
            ->where('r.report_date', $date)->when($driver, fn ($q) => $q->where('r.driver_id', $driver))
            ->orderBy('u.name')->get(['r.*', 'u.name']);
        return response()->json(compact('trips', 'submissions') + $this->reportTotals($date, $driver, $vehicle))->header('Cache-Control', 'no-store');
    }

    public function submitReport(Request $request)
    {
        $staff = $this->staff($request, 'driver');
        $date = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today'])['date'];
        DB::transaction(function () use ($date, $staff) {
            DB::table('driver_profiles')->where('user_id', $staff->id)->lockForUpdate()->first();
            $totals = $this->reportTotals($date, $staff->id);
            abort_unless($totals['completed'] > 0, 422, 'There are no completed trips for this date.');
            $existing = DB::table('daily_reports')->where(['driver_id' => $staff->id, 'report_date' => $date])->first();
            if ($existing && $existing->trip_count == $totals['completed'] && $existing->fares == $totals['fares'] && $existing->received == $totals['received']) {
                return;
            }
            DB::table('daily_reports')->updateOrInsert(['driver_id' => $staff->id, 'report_date' => $date], [
                'trip_count' => $totals['completed'], 'fares' => $totals['fares'], 'received' => $totals['received'],
                'submitted_at' => now(), 'reviewed_at' => null, 'reviewed_by' => null,
            ]);
        }, 3);
        return ['ok' => true];
    }

    public function reviewReport(Request $request)
    {
        $staff = $this->staff($request, 'admin');
        $id = $request->validate(['id' => 'required|integer|min:1'])['id'];
        DB::transaction(function () use ($id, $staff) {
            $report = DB::table('daily_reports')->find($id);
            abort_unless($report, 404, 'Report not found.');
            DB::table('driver_profiles')->where('user_id', $report->driver_id)->lockForUpdate()->first();
            $report = DB::table('daily_reports')->lockForUpdate()->find($id);
            $totals = $this->reportTotals($report->report_date, $report->driver_id);
            abort_if($report->trip_count != $totals['completed'] || $report->fares != $totals['fares'] || $report->received != $totals['received'],
                409, 'The totals changed. Ask the driver to resubmit the report.');
            DB::table('daily_reports')->where('id', $id)->whereNull('reviewed_at')->update(['reviewed_at' => now(), 'reviewed_by' => $staff->id]);
        }, 3);
        return ['ok' => true];
    }
}
