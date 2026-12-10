<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerFeedbackAndPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function seedMerchantAndFood(): array
    {
        $merchant = User::factory()->create(['role' => 'merchant', 'name' => 'Owner Bakery']);
        MerchantProfile::create([
            'user_id' => $merchant->id,
            'business_name' => 'Rafi Bakery',
            'address' => 'Jl. Merdeka 10',
            'is_verified' => true,
        ]);
        $category = FoodCategory::create(['name' => 'Bakery', 'icon' => 'bakery_dining']);
        $food = FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $category->id,
            'name' => 'Croissant Box',
            'description' => 'Fresh butter croissants',
            'original_price' => 50000,
            'discounted_price' => 25000,
            'stock' => 10,
            'pickup_deadline' => now()->addHours(5),
            'is_active' => true,
        ]);

        return [$merchant, $food];
    }

    public function test_customer_can_update_profile_and_manage_favorites(): void
    {
        [$merchant, $food] = $this->seedMerchantAndFood();
        $customer = User::factory()->create(['role' => 'customer', 'name' => 'Old Name']);

        Sanctum::actingAs($customer);

        // Update profile
        $this->putJson('/api/user/profile', [
            'name' => 'New Customer Name',
            'phone' => '08123456789',
        ])->assertStatus(200)
            ->assertJsonPath('user.name', 'New Customer Name')
            ->assertJsonPath('user.phone', '08123456789');

        // Toggle favorite food and merchant
        $this->postJson("/api/customer/favorites/foods/{$food->id}")
            ->assertStatus(200)
            ->assertJsonPath('is_favorited', true);

        $this->postJson("/api/customer/favorites/merchants/{$merchant->id}")
            ->assertStatus(200)
            ->assertJsonPath('is_favorited', true);

        $this->getJson('/api/customer/favorites')
            ->assertStatus(200)
            ->assertJsonCount(1, 'foods')
            ->assertJsonCount(1, 'merchants');

        // Toggle off food
        $this->postJson("/api/customer/favorites/foods/{$food->id}")
            ->assertStatus(200)
            ->assertJsonPath('is_favorited', false);
    }

    public function test_customer_reviews_go_to_merchant_and_reports_go_to_admin(): void
    {
        [$merchant] = $this->seedMerchantAndFood();
        $customer = User::factory()->create([
            'role' => 'customer',
            'name' => 'Andi Pelapor',
            'email' => 'andi@example.com',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        Sanctum::actingAs($customer);

        // Submit review
        $this->postJson("/api/customer/merchants/{$merchant->id}/reviews", [
            'rating' => 5,
            'comment' => 'Rotinya masih hangat dan enak!',
        ])->assertStatus(201)
            ->assertJsonPath('review.rating', 5);

        // Submit report
        $reportRes = $this->postJson("/api/customer/merchants/{$merchant->id}/reports", [
            'reason' => 'Food quality / expired item',
            'description' => 'Produk terasa basi saat dibuka.',
        ])->assertStatus(201)
            ->assertJsonPath('report.status', 'pending');

        $reportId = $reportRes->json('report.id');

        // Merchant sees customer review
        Sanctum::actingAs($merchant);
        $this->getJson('/api/merchant/reviews')
            ->assertStatus(200)
            ->assertJsonPath('reviews_count', 1)
            ->assertJsonPath('reviews.0.comment', 'Rotinya masih hangat dan enak!');

        // Admin sees report with customer & merchant info and can update decision
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('stats.pending_reports', 1);

        $this->getJson('/api/admin/reports')
            ->assertStatus(200)
            ->assertJsonPath('reports.0.customer.name', 'Andi Pelapor')
            ->assertJsonPath('reports.0.merchant.merchant_profile.business_name', 'Rafi Bakery');

        $this->patchJson("/api/admin/reports/{$reportId}", [
            'status' => 'resolved',
            'admin_notes' => 'Warned merchant and verified stock.',
        ])->assertStatus(200)
            ->assertJsonPath('report.status', 'resolved');
    }

    public function test_qris_order_requires_payment_proof_and_generates_pickup_barcode_on_accept(): void
    {
        Storage::fake('public');
        [$merchant, $food] = $this->seedMerchantAndFood();
        $customer = User::factory()->create(['role' => 'customer']);

        Sanctum::actingAs($customer);
        $orderRes = $this->postJson('/api/customer/orders', [
            'items' => [['food_listing_id' => $food->id, 'quantity' => 1]],
            'payment_method' => 'qris',
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_method', 'qris')
            ->assertJsonPath('order.payment_status', 'unpaid');

        $orderId = $orderRes->json('order.id');

        // Merchant cannot accept before payment proof is uploaded
        Sanctum::actingAs($merchant);
        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'accepted'])
            ->assertStatus(422);

        // Customer uploads QRIS proof
        Sanctum::actingAs($customer);
        $this->postJson("/api/customer/orders/{$orderId}/payment-proof", [
            'payment_proof' => UploadedFile::fake()->image('qris_receipt.jpg'),
        ])->assertStatus(200)
            ->assertJsonPath('order.payment_status', 'waiting_verification');

        // Merchant accepts -> payment_status becomes paid and pickup_code is generated
        Sanctum::actingAs($merchant);
        $acceptRes = $this->patchJson("/api/merchant/orders/{$orderId}/status", [
            'status' => 'accepted',
        ])->assertStatus(200)
            ->assertJsonPath('order.status', 'accepted')
            ->assertJsonPath('order.payment_status', 'paid');

        $this->assertNotNull($acceptRes->json('order.pickup_code'));
    }

    public function test_cod_order_accept_generates_pickup_barcode_and_completes_payment_on_pickup(): void
    {
        [$merchant, $food] = $this->seedMerchantAndFood();
        $customer = User::factory()->create(['role' => 'customer']);

        Sanctum::actingAs($customer);
        $orderRes = $this->postJson('/api/customer/orders', [
            'items' => [['food_listing_id' => $food->id, 'quantity' => 2]],
            'payment_method' => 'cod',
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_method', 'cod')
            ->assertJsonPath('order.payment_status', 'pay_at_pickup');

        $orderId = $orderRes->json('order.id');

        Sanctum::actingAs($merchant);
        $acceptRes = $this->patchJson("/api/merchant/orders/{$orderId}/status", [
            'status' => 'accepted',
        ])->assertStatus(200)
            ->assertJsonPath('order.status', 'accepted');

        $this->assertNotNull($acceptRes->json('order.pickup_code'));

        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'ready'])
            ->assertStatus(200);

        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'picked_up'])
            ->assertStatus(200)
            ->assertJsonPath('order.payment_status', 'paid');
    }
}
