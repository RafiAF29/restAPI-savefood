<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FoodListing;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class OrderController extends Controller
{
    /**
     * Customer: Create a new order (QRIS or COD pickup).
     * Uses DB transaction to prevent overselling.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1',
            'items.*.food_listing_id' => 'required|exists:food_listings,id',
            'items.*.quantity' => 'required|integer|min:1',
            'payment_method' => 'sometimes|in:qris,cod',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $order = DB::transaction(function () use ($request) {
                $customerId = $request->user()->id;
                $items = $request->items;
                $paymentMethod = $request->input('payment_method', 'cod');
                $paymentStatus = $paymentMethod === 'qris' ? 'unpaid' : 'pay_at_pickup';
                $merchantId = null;
                $totalAmount = 0;
                $orderItems = [];

                foreach ($items as $item) {
                    $food = FoodListing::lockForUpdate()->find($item['food_listing_id']);

                    if (!$food) {
                        throw new \Exception("Food listing not found.");
                    }

                    if ($merchantId === null) {
                        $merchantId = $food->merchant_id;
                    } elseif ($food->merchant_id !== $merchantId) {
                        throw new \Exception("All items must be from the same merchant.");
                    }

                    if ($food->merchant_id === $customerId) {
                        throw new \Exception("You cannot order your own food.");
                    }

                    if (!$food->is_active) {
                        throw new \Exception("{$food->name} is no longer available.");
                    }

                    if ($food->pickup_deadline->isPast()) {
                        throw new \Exception("{$food->name} has passed the pickup deadline.");
                    }

                    if ($food->stock < $item['quantity']) {
                        throw new \Exception("{$food->name} only has {$food->stock} left in stock.");
                    }

                    $food->decrement('stock', $item['quantity']);

                    $subtotal = $food->discounted_price * $item['quantity'];
                    $totalAmount += $subtotal;

                    $orderItems[] = [
                        'food_listing_id' => $food->id,
                        'food_name' => $food->name,
                        'quantity' => $item['quantity'],
                        'unit_price' => $food->discounted_price,
                        'subtotal' => $subtotal,
                    ];
                }

                $order = Order::create([
                    'order_number' => Order::generateOrderNumber(),
                    'customer_id' => $customerId,
                    'merchant_id' => $merchantId,
                    'status' => 'pending',
                    'total_amount' => $totalAmount,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus,
                    'notes' => $request->notes,
                ]);

                foreach ($orderItems as $oi) {
                    $order->items()->create($oi);
                }

                return $order;
            });

            $order->load(['items.foodListing', 'merchant.merchantProfile']);

            return response()->json([
                'message' => 'Order placed successfully!',
                'order' => $order,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Customer: Upload QRIS payment proof image.
     */
    public function uploadPaymentProof(Request $request, $id)
    {
        $order = Order::where('customer_id', $request->user()->id)
            ->findOrFail($id);

        if ($order->payment_method !== 'qris') {
            return response()->json([
                'message' => 'Payment proof is only required for QRIS orders.',
            ], 422);
        }

        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Payment proof can only be uploaded for pending orders.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'payment_proof' => 'required|image|mimes:jpeg,png,jpg|max:4096',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($order->payment_proof) {
            Storage::disk('public')->delete($order->payment_proof);
        }

        $path = $request->file('payment_proof')->store('payment-proofs', 'public');

        $order->update([
            'payment_proof' => $path,
            'payment_status' => 'waiting_verification',
            'payment_submitted_at' => now(),
        ]);

        return response()->json([
            'message' => 'Payment proof submitted. Waiting for merchant confirmation.',
            'order' => $order->fresh(['items.foodListing', 'merchant.merchantProfile']),
        ]);
    }

    /**
     * Customer: List my orders.
     */
    public function customerOrders(Request $request)
    {
        $query = Order::where('customer_id', $request->user()->id)
            ->with(['items.foodListing', 'merchant.merchantProfile'])
            ->latest();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->paginate(20);

        return response()->json([
            'orders' => $orders->items(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    /**
     * Customer: View single order detail.
     */
    public function customerOrderDetail(Request $request, $id)
    {
        $order = Order::where('customer_id', $request->user()->id)
            ->with(['items.foodListing', 'merchant.merchantProfile'])
            ->findOrFail($id);

        return response()->json(['order' => $order]);
    }

    /**
     * Customer: Cancel an order (only if pending).
     */
    public function cancelOrder(Request $request, $id)
    {
        $order = Order::where('customer_id', $request->user()->id)
            ->findOrFail($id);

        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Only pending orders can be cancelled.',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            foreach ($order->items as $item) {
                $food = FoodListing::find($item->food_listing_id);
                if ($food) {
                    $food->increment('stock', $item->quantity);
                }
            }

            $order->update(['status' => 'cancelled']);
        });

        return response()->json([
            'message' => 'Order cancelled successfully.',
            'order' => $order->fresh(['items.foodListing', 'merchant.merchantProfile']),
        ]);
    }

    /**
     * Merchant: List orders for my store.
     */
    public function merchantOrders(Request $request)
    {
        $query = Order::where('merchant_id', $request->user()->id)
            ->with(['items.foodListing', 'customer'])
            ->latest();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->paginate(20);

        return response()->json([
            'orders' => $orders->items(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    /**
     * Merchant: View single order detail.
     */
    public function merchantOrderDetail(Request $request, $id)
    {
        $order = Order::where('merchant_id', $request->user()->id)
            ->with(['items.foodListing', 'customer'])
            ->findOrFail($id);

        return response()->json(['order' => $order]);
    }

    /**
     * Merchant: Update order status.
     * Flow: pending -> accepted -> ready -> picked_up
     *        pending -> rejected
     */
    public function updateStatus(Request $request, $id)
    {
        $order = Order::where('merchant_id', $request->user()->id)
            ->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:accepted,ready,picked_up,rejected',
            'rejection_reason' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $newStatus = $request->status;
        $validTransitions = [
            'pending' => ['accepted', 'rejected'],
            'accepted' => ['ready'],
            'ready' => ['picked_up'],
        ];

        $allowed = $validTransitions[$order->status] ?? [];

        if (!in_array($newStatus, $allowed)) {
            return response()->json([
                'message' => "Cannot change status from '{$order->status}' to '{$newStatus}'.",
            ], 422);
        }

        if ($newStatus === 'accepted'
            && $order->payment_method === 'qris'
            && $order->payment_status === 'unpaid'
        ) {
            return response()->json([
                'message' => 'Customer has not submitted QRIS payment proof yet.',
            ], 422);
        }

        $updateData = ['status' => $newStatus];

        if ($newStatus === 'accepted') {
            if ($order->payment_method === 'qris' && $order->payment_status === 'waiting_verification') {
                $updateData['payment_status'] = 'paid';
            }
            if (!$order->pickup_code) {
                $updateData['pickup_code'] = Order::generatePickupCode();
            }
        }

        if ($newStatus === 'rejected') {
            $updateData['rejection_reason'] = $request->rejection_reason;

            DB::transaction(function () use ($order, $updateData) {
                foreach ($order->items as $item) {
                    $food = FoodListing::find($item->food_listing_id);
                    if ($food) {
                        $food->increment('stock', $item->quantity);
                    }
                }
                $order->update($updateData);
            });
        } elseif ($newStatus === 'picked_up') {
            $updateData['pickup_time'] = now();
            $updateData['payment_status'] = 'paid';
            $order->update($updateData);
        } else {
            $order->update($updateData);
        }

        return response()->json([
            'message' => "Order status updated to {$newStatus}.",
            'order' => $order->fresh(['items.foodListing', 'customer']),
        ]);
    }
}
