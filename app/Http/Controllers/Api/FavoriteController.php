<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Favorite;
use App\Models\FoodListing;
use App\Models\User;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $foodIds = Favorite::where('user_id', $userId)
            ->whereNotNull('food_listing_id')
            ->pluck('food_listing_id');

        $merchantIds = Favorite::where('user_id', $userId)
            ->whereNotNull('merchant_id')
            ->pluck('merchant_id');

        $foods = FoodListing::whereIn('id', $foodIds)
            ->with(['category', 'merchant.merchantProfile'])
            ->latest()
            ->get();

        $merchants = User::whereIn('id', $merchantIds)
            ->where('role', 'merchant')
            ->with('merchantProfile')
            ->withCount(['foodListings' => function ($q) {
                $q->available();
            }])
            ->withAvg('reviewsReceived', 'rating')
            ->withCount('reviewsReceived')
            ->get();

        return response()->json([
            'foods' => $foods,
            'merchants' => $merchants,
            'favorite_food_ids' => $foodIds,
            'favorite_merchant_ids' => $merchantIds,
        ]);
    }

    public function toggleFood(Request $request, $foodId)
    {
        FoodListing::findOrFail($foodId);
        $userId = $request->user()->id;

        $existing = Favorite::where('user_id', $userId)
            ->where('food_listing_id', $foodId)
            ->first();

        if ($existing) {
            $existing->delete();
            return response()->json([
                'message' => 'Removed food from favorites',
                'is_favorited' => false,
            ]);
        }

        Favorite::create([
            'user_id' => $userId,
            'food_listing_id' => $foodId,
        ]);

        return response()->json([
            'message' => 'Added food to favorites',
            'is_favorited' => true,
        ]);
    }

    public function toggleMerchant(Request $request, $merchantId)
    {
        User::where('role', 'merchant')->findOrFail($merchantId);
        $userId = $request->user()->id;

        $existing = Favorite::where('user_id', $userId)
            ->where('merchant_id', $merchantId)
            ->first();

        if ($existing) {
            $existing->delete();
            return response()->json([
                'message' => 'Removed merchant from favorites',
                'is_favorited' => false,
            ]);
        }

        Favorite::create([
            'user_id' => $userId,
            'merchant_id' => $merchantId,
        ]);

        return response()->json([
            'message' => 'Added merchant to favorites',
            'is_favorited' => true,
        ]);
    }
}
