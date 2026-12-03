<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAction;
use App\Enums\NotificationType;
use App\Exceptions\PaymentFailedException;
use App\Exceptions\RefundConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\RefundRequestResource;
use App\Models\Notification;
use App\Models\RefundRequest;
use App\Services\Payment\RefundService;
use App\Traits\LogsAdminActions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminRefundController extends Controller
{
    use LogsAdminActions;

    public function index(Request $request): JsonResponse
    {
        $query = RefundRequest::with('booking', 'customer');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $refunds = $query->paginate($request->integer('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $refunds->items(),
            'pagination' => $this->paginationMeta($refunds),
        ]);
    }

    public function show(RefundRequest $refund): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $refund->load('booking', 'customer')]);
    }

    public function process(Request $request, RefundRequest $refund, RefundService $refundService): JsonResponse
    {
        $validated = $request->validate([
            'admin_notes' => ['nullable', 'string', 'max:1000'],
            'transfer_proof' => ['nullable', 'string', 'max:2048'],
        ]);

        $notes = isset($validated['admin_notes']) ? (string) $validated['admin_notes'] : null;
        $proof = isset($validated['transfer_proof']) && $validated['transfer_proof'] !== ''
            ? (string) $validated['transfer_proof']
            : null;
        $before = ['status' => $refund->status];

        try {
            $refund = $refundService->process($refund, $request->user()?->id, $notes, $proof);
        } catch (RefundConflictException $exception) {
            return $this->conflict($exception);
        } catch (PaymentFailedException $exception) {
            if ($exception->manualRefundAllowed) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'error' => [
                        'code' => 'REFUND_MANUAL_REQUIRED',
                        'message' => 'Refund API tidak mendukung channel ini. Gunakan bukti transfer manual.',
                    ],
                ], 409);
            }

            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'REFUND_FAILED', 'message' => 'Gagal memproses refund. Silakan coba lagi.'],
            ], 502);
        }

        $this->logAdminAction(
            $request,
            AdminAction::ProcessRefund->value,
            'refund_request',
            $refund->id,
            $before,
            ['status' => $refund->status, 'admin_notes' => $notes],
        );

        $fresh = $refund->fresh();

        if ($fresh->status === 'processed') {
            $this->notifyRefundOutcome($fresh, 'processed');
        }

        return response()->json([
            'success' => true,
            'data' => new RefundRequestResource($fresh),
            'message' => $fresh->status === 'processed' ? 'Refund processed' : 'Refund sedang diproses',
        ]);
    }

    public function reject(Request $request, RefundRequest $refund, RefundService $refundService): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $reason = isset($validated['reason']) ? (string) $validated['reason'] : null;
        $before = ['status' => $refund->status];

        try {
            $refund = $refundService->reject($refund, $request->user()?->id, $reason);
        } catch (RefundConflictException $exception) {
            return $this->conflict($exception);
        }

        $this->logAdminAction(
            $request,
            AdminAction::RejectRefund->value,
            'refund_request',
            $refund->id,
            $before,
            ['status' => $refund->status, 'admin_notes' => $reason],
        );

        $this->notifyRefundOutcome($refund->fresh(), 'rejected');

        return response()->json(['success' => true, 'message' => 'Refund rejected']);
    }

    /**
     * @param  'processed'|'rejected'  $outcome
     */
    private function notifyRefundOutcome(RefundRequest $refund, string $outcome): void
    {
        $refund->load(['booking', 'customer']);

        $isProcessed = $outcome === 'processed';

        Notification::create([
            'recipient_id' => $refund->customer_id,
            'recipient_type' => 'customer',
            'subject' => $isProcessed ? 'Refund Diproses' : 'Refund Ditolak',
            'message' => $isProcessed
                ? "Refund untuk booking {$refund->booking->booking_reference} telah diproses."
                : 'Refund untuk booking '.$refund->booking->booking_reference.' ditolak: '.($refund->admin_notes ?? '-'),
            'notification_type' => $isProcessed
                ? NotificationType::RefundProcessed->value
                : NotificationType::RefundRejected->value,
            'related_entity_type' => 'refund_request',
            'related_entity_id' => $refund->id,
            'sent_at' => now(),
            'delivery_status' => 'sent',
        ]);
    }

    private function conflict(RefundConflictException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'data' => null,
            'error' => ['code' => 'CONFLICT', 'message' => $exception->getMessage()],
        ], 409);
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginated
     * @return array{total: int, per_page: int, current_page: int, last_page: int}
     */
    private function paginationMeta(LengthAwarePaginator $paginated): array
    {
        return [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
        ];
    }
}
