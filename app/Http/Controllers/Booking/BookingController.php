<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Events\BookingCheckIn;
use App\Events\BookingExtended;
use App\Exceptions\BookingTimeWindowException;
use App\Exceptions\CafeNotActiveException;
use App\Exceptions\RefundConflictException;
use App\Exceptions\SlotNotAvailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Booking\CancelBookingRequest;
use App\Http\Requests\Booking\ExtendBookingRequest;
use App\Http\Requests\Booking\RescheduleBookingRequest;
use App\Http\Requests\Booking\StoreBookingRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\RefundRequestResource;
use App\Models\Booking;
use App\Models\Cafe;
use App\Models\Table;
use App\Services\Booking\AvailabilityService;
use App\Services\Booking\BookingService;
use App\Services\Booking\BookingWizardService;
use App\Services\Payment\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BookingController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly AvailabilityService $availabilityService,
        private readonly BookingWizardService $wizardService,
    ) {}

    /**
     * Place a full reservation (booking + pre-order + payment) via Inertia.
     */
    public function storeBooking(Request $request, Cafe $cafe): RedirectResponse
    {
        $validated = $request->validate([
            'table_id' => ['required', 'integer', 'exists:tables,id'],
            'booking_rule_id' => ['nullable', 'integer', 'exists:booking_rules,id'],
            'booking_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:30', 'max:1440'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:20'],
            'customer_notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.menu_item_id' => ['required', 'integer', Rule::exists('menu_items', 'id')->where('cafe_id', $cafe->id)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        try {
            $result = $this->wizardService->place($request->user(), $cafe, $validated);
        } catch (SlotNotAvailableException|BookingTimeWindowException|CafeNotActiveException $exception) {
            return back()->with('error', $exception->getMessage())->withInput();
        }

        return redirect()->route('cafes.book', $cafe)->with([
            'booking_success' => true,
            'booking_reference' => $result['booking']->booking_reference,
            'payment_url' => $result['payment_url'],
        ]);
    }

    public function availability(Request $request): JsonResponse
    {
        $request->validate([
            'cafe_id' => ['required', 'exists:cafes,id'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'guests' => ['sometimes', 'integer', 'min:1'],
            'start_time' => ['sometimes', 'date_format:H:i'],
        ]);

        $cafe = Cafe::with('tables.bookingRule')
            ->findOrFail($request->integer('cafe_id'));

        $tablesQuery = $cafe->tables()->active();

        if ($request->filled('guests')) {
            $tablesQuery->where('capacity', '>=', $request->integer('guests'));
        }

        $tables = $tablesQuery->get();
        $date = $request->string('date')->toString();

        $result = $tables->map(fn (Table $table) => [
            'table_id' => $table->id,
            'name' => $table->name,
            'capacity' => $table->capacity,
            'type' => $table->table_type,
            'slots' => $this->availabilityService->getSlots($table->id, $date, $cafe->id, $cafe->operational_hours),
        ]);

        return response()->json([
            'success' => true,
            'data' => ['date' => $date, 'tables' => $result],
        ]);
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        $booking = $this->bookingService->create($request->toDto(), $request->user()->id);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
        ], 201);
    }

    public function show(Request $request, Booking $booking): JsonResponse
    {
        $user = $request->user();

        if ($booking->customer_id !== $user->id && $booking->cafe->owner_id !== $user->id) {
            abort(403);
        }

        $booking->load(['cafe', 'table', 'payment', 'menuOrders.items.menuItem']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
        ]);
    }

    public function cancel(CancelBookingRequest $request, Booking $booking): JsonResponse
    {
        if ($booking->customer_id !== $request->user()->id) {
            abort(403);
        }

        $this->bookingService->cancel($booking, 'customer', $request->input('reason'));

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking->fresh()),
        ]);
    }

    public function reschedule(RescheduleBookingRequest $request, Booking $booking): JsonResponse
    {
        if ($booking->customer_id !== $request->user()->id) {
            abort(403);
        }

        $booking = $this->bookingService->reschedule($booking, $request->toDto());

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
        ]);
    }

    public function checkIn(Request $request, Booking $booking): JsonResponse
    {
        $user = $request->user();

        if ($booking->customer_id !== $user->id && $booking->cafe->owner_id !== $user->id) {
            abort(403);
        }

        if ($booking->status !== 'confirmed') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'INVALID_STATUS', 'message' => 'Booking harus berstatus confirmed'],
            ], 409);
        }

        if ($booking->check_in_time !== null) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'ALREADY_CHECKED_IN', 'message' => 'Sudah check-in sebelumnya'],
            ], 409);
        }

        $booking->update(['check_in_time' => now()]);
        BookingCheckIn::dispatch($booking->id);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking->fresh()),
        ]);
    }

    public function extend(ExtendBookingRequest $request, Booking $booking): JsonResponse
    {
        $user = $request->user();

        if ($booking->customer_id !== $user->id && $booking->cafe->owner_id !== $user->id) {
            abort(403);
        }

        if (! in_array($booking->status, ['confirmed'], true)) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'INVALID_STATUS', 'message' => 'Booking harus berstatus confirmed'],
            ], 422);
        }

        if ($booking->extend_count >= 3) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'EXTEND_LIMIT', 'message' => 'Batas perpanjangan tercapai (maks 3x)'],
            ], 422);
        }

        $additionalMinutes = $request->integer('additional_minutes');
        $totalDuration = $booking->duration_minutes + $additionalMinutes;

        if ($totalDuration > $booking->duration_minutes * 2) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'EXTEND_LIMIT', 'message' => 'Total durasi tidak boleh melebihi 2x durasi awal'],
            ], 422);
        }

        $this->bookingService->extend($booking, $additionalMinutes);
        BookingExtended::dispatch($booking->id, $additionalMinutes);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking->fresh()),
        ]);
    }

    public function refundRequest(Request $request, Booking $booking, RefundService $refundService): JsonResponse
    {
        if ($booking->customer_id !== $request->user()->id) {
            abort(403);
        }

        if ($booking->status === 'completed' || $booking->check_in_time !== null) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'BOOKING_NOT_REFUNDABLE', 'message' => 'Booking yang sudah selesai atau check-in tidak dapat direfund'],
            ], 422);
        }

        if ($booking->cancellationDeadline()->isPast()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'REFUND_WINDOW_CLOSED', 'message' => 'Refund hanya dapat diajukan minimal 3 jam sebelum waktu booking'],
            ], 422);
        }

        if ($booking->payment_status !== 'paid') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'NOT_PAID', 'message' => 'Booking belum dibayar'],
            ], 422);
        }

        $payment = $booking->payment;

        if ($payment === null || $payment->status !== 'success') {
            $payment = $booking->payments()->where('status', 'success')->latest('id')->first();
        }

        if ($payment === null || $payment->status !== 'success') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'NO_PAYMENT', 'message' => 'Pembayaran utama tidak ditemukan'],
            ], 422);
        }

        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_holder_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $refund = $refundService->requestByCustomer($booking, $payment, $request->user()->id, [
                'bank_name' => (string) $validated['bank_name'],
                'account_number' => (string) $validated['account_number'],
                'account_holder_name' => (string) $validated['account_holder_name'],
                'reason' => (string) $validated['reason'],
            ]);
        } catch (RefundConflictException $exception) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'CONFLICT', 'message' => $exception->getMessage()],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => new RefundRequestResource($refund),
        ], $refund->wasRecentlyCreated ? 201 : 200);
    }
}
