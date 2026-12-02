<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    /**
     * Admin dashboard overview stats.
     */
    public function dashboard()
    {
        $totalUsers = User::count();
        $totalCustomers = User::where('role', 'customer')->count();
        $totalMerchants = User::where('role', 'merchant')->count();

        $verifiedMerchants = MerchantProfile::where('is_verified', true)->count();
        $unverifiedMerchants = User::where('role', 'merchant')
            ->where(function ($q) {
                $q->whereDoesntHave('merchantProfile')
                    ->orWhereHas('merchantProfile', function ($pq) {
                        $pq->where('is_verified', false);
                    });
            })->count();

        $totalListings = FoodListing::count();
        $activeListings = FoodListing::available()->count();

        $totalOrders = Order::count();
        $pendingOrders = Order::where('status', 'pending')->count();
        $completedOrders = Order::where('status', 'picked_up')->count();
        $totalRevenue = (float) Order::where('status', 'picked_up')->sum('total_amount');

        return response()->json([
            'stats' => [
                'total_users' => $totalUsers,
                'total_customers' => $totalCustomers,
                'total_merchants' => $totalMerchants,
                'verified_merchants' => $verifiedMerchants,
                'unverified_merchants' => $unverifiedMerchants,
                'total_listings' => $totalListings,
                'active_listings' => $activeListings,
                'total_orders' => $totalOrders,
                'pending_orders' => $pendingOrders,
                'completed_orders' => $completedOrders,
                'total_revenue' => $totalRevenue,
            ],
        ]);
    }

    /**
     * List all users with optional role and search filters.
     */
    public function users(Request $request)
    {
        $query = User::with('merchantProfile')->latest();

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->paginate(20);

        return response()->json([
            'users' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    /**
     * Delete a non-admin user.
     */
    public function deleteUser(Request $request, $id)
    {
        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'You cannot delete your own account.',
            ], 422);
        }

        if ($user->isAdmin()) {
            return response()->json([
                'message' => 'Cannot delete another admin account.',
            ], 403);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'message' => 'User deleted successfully.',
        ]);
    }

    /**
     * List all merchants with verification status and listing counts.
     */
    public function merchants(Request $request)
    {
        $query = User::where('role', 'merchant')
            ->with('merchantProfile')
            ->withCount('foodListings')
            ->latest();

        if ($request->has('verified')) {
            $verified = filter_var($request->verified, FILTER_VALIDATE_BOOLEAN);
            if ($verified) {
                $query->whereHas('merchantProfile', function ($q) {
                    $q->where('is_verified', true);
                });
            } else {
                $query->where(function ($q) {
                    $q->whereDoesntHave('merchantProfile')
                        ->orWhereHas('merchantProfile', function ($pq) {
                            $pq->where('is_verified', false);
                        });
                });
            }
        }

        $merchants = $query->paginate(20);

        return response()->json([
            'merchants' => $merchants->items(),
            'meta' => [
                'current_page' => $merchants->currentPage(),
                'last_page' => $merchants->lastPage(),
                'total' => $merchants->total(),
            ],
        ]);
    }

    /**
     * Verify or unverify a merchant.
     */
    public function verifyMerchant(Request $request, $id)
    {
        $merchant = User::where('role', 'merchant')->findOrFail($id);

        $profile = $merchant->merchantProfile()->firstOrCreate(
            ['user_id' => $merchant->id],
            [
                'business_name' => $merchant->name,
                'is_verified' => false,
            ]
        );

        $newState = $request->has('is_verified')
            ? filter_var($request->is_verified, FILTER_VALIDATE_BOOLEAN)
            : !$profile->is_verified;

        $profile->update(['is_verified' => $newState]);

        return response()->json([
            'message' => $newState ? 'Merchant verified successfully.' : 'Merchant verification revoked.',
            'merchant' => $merchant->fresh(['merchantProfile']),
        ]);
    }

    /**
     * List all food listings for moderation.
     */
    public function foods(Request $request)
    {
        $query = FoodListing::with(['category', 'merchant.merchantProfile'])->latest();

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        if ($request->has('is_active')) {
            $active = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $active);
        }

        $foods = $query->paginate(20);

        return response()->json([
            'foods' => $foods->items(),
            'meta' => [
                'current_page' => $foods->currentPage(),
                'last_page' => $foods->lastPage(),
                'total' => $foods->total(),
            ],
        ]);
    }

    /**
     * Toggle active status of any food listing.
     */
    public function toggleFood($id)
    {
        $food = FoodListing::findOrFail($id);
        $food->update(['is_active' => !$food->is_active]);

        return response()->json([
            'message' => $food->is_active ? 'Listing activated.' : 'Listing deactivated.',
            'food' => $food->fresh(['category', 'merchant.merchantProfile']),
        ]);
    }

    /**
     * Delete any food listing (moderation).
     */
    public function deleteFood($id)
    {
        $food = FoodListing::findOrFail($id);

        if ($food->image) {
            Storage::disk('public')->delete($food->image);
        }

        $food->delete();

        return response()->json([
            'message' => 'Food listing deleted by admin.',
        ]);
    }

    /**
     * List all orders across the platform.
     */
    public function orders(Request $request)
    {
        $query = Order::with(['items', 'customer', 'merchant.merchantProfile'])->latest();

        if ($request->filled('status')) {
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
}
