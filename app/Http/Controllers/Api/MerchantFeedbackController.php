<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Favorite;
use App\Models\FoodListing;
use App\Models\MerchantReport;
use App\Models\MerchantReview;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MerchantFeedbackController extends Controller
{
    /**
     * Public merchant detail with active listings, rating summary, and reviews.
     */
    public function showPublic(Request $request, $id)
    {
        $merchant = User::where('role', 'merchant')
            ->with('merchantProfile')
            ->withAvg('reviewsReceived', 'rating')
            ->withCount('reviewsReceived')
            ->findOrFail($id);

        $foods = FoodListing::available()
            ->where('merchant_id', $merchant->id)
            ->with(['category', 'merchant.merchantProfile'])
            ->latest()
            ->get();

        $reviews = MerchantReview::where('merchant_id', $merchant->id)
            ->with('customer:id,name')
            ->latest()
            ->limit(20)
            ->get();

        $isFavorited = false;
        $authUser = $request->user('sanctum');
        if ($authUser) {
            $isFavorited = Favorite::where('user_id', $authUser->id)
                ->where('merchant_id', $merchant->id)
                ->exists();
        }

        return response()->json([
            'merchant' => $merchant,
            'avg_rating' => round((float) ($merchant->reviews_received_avg_rating ?? 0), 1),
            'reviews_count' => $merchant->reviews_received_count ?? 0,
            'is_favorited' => $isFavorited,
            'foods' => $foods,
            'reviews' => $reviews,
        ]);
    }

    /**
     * Public list of reviews for a merchant.
     */
    public function reviews($id)
    {
        $merchant = User::where('role', 'merchant')->findOrFail($id);

        $reviews = MerchantReview::where('merchant_id', $merchant->id)
            ->with('customer:id,name')
            ->latest()
            ->paginate(20);

        $avgRating = MerchantReview::where('merchant_id', $merchant->id)->avg('rating') ?? 0;

        return response()->json([
            'avg_rating' => round((float) $avgRating, 1),
            'reviews_count' => $reviews->total(),
            'reviews' => $reviews->items(),
        ]);
    }

    /**
     * Customer: submit a review for a merchant.
     */
    public function storeReview(Request $request, $id)
    {
        $merchant = User::where('role', 'merchant')->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
            'order_id' => 'nullable|exists:orders,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $review = MerchantReview::create([
            'customer_id' => $request->user()->id,
            'merchant_id' => $merchant->id,
            'order_id' => $request->order_id,
            'rating' => $request->rating,
            'comment' => $request->comment,
        ]);

        $review->load('customer:id,name');

        return response()->json([
            'message' => 'Review submitted successfully',
            'review' => $review,
        ], 201);
    }

    /**
     * Customer: report a merchant (goes to Admin).
     */
    public function storeReport(Request $request, $id)
    {
        $merchant = User::where('role', 'merchant')->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:255',
            'description' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $report = MerchantReport::create([
            'customer_id' => $request->user()->id,
            'merchant_id' => $merchant->id,
            'reason' => $request->reason,
            'description' => $request->description,
            'status' => 'pending',
        ]);

        $report->load(['customer:id,name,email', 'merchant.merchantProfile']);

        return response()->json([
            'message' => 'Report submitted to admin for review',
            'report' => $report,
        ], 201);
    }

    /**
     * Merchant: view all customer reviews for my business.
     */
    public function merchantReviews(Request $request)
    {
        $merchantId = $request->user()->id;

        $reviews = MerchantReview::where('merchant_id', $merchantId)
            ->with('customer:id,name')
            ->latest()
            ->paginate(20);

        $avgRating = MerchantReview::where('merchant_id', $merchantId)->avg('rating') ?? 0;

        return response()->json([
            'avg_rating' => round((float) $avgRating, 1),
            'reviews_count' => $reviews->total(),
            'reviews' => $reviews->items(),
        ]);
    }
}
