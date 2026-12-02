<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function seedFood(int $stock = 5, bool $expired = false, bool $active = true): array
    {
        $merchant = User::factory()->create(['role' => 'merchant']);
        MerchantProfile::create([
            'user_id' => $merchant->id,
            'business_name' => 'Dapur Lestari',
            'address' => 'Jl. Braga No. 8',
            'is_verified' => true,
        ]);
        $category = FoodCategory::create(['name' => 'Meals', 'icon' => 'rice_bowl']);

        $food = FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $category->id,
            'name' => 'Nasi Liwet Box',
            'description' => 'Complete meal',
            'original_price' => 40000,
            'discounted_price' => 20000,
            'stock' => $stock,
            'pickup_deadline' => $expired ? now()->subHour() : now()->addHours(4),
            'is_active' => $active,
        ]);

        return [$merchant, $food];
    }

    public function test_customer_order_deducts_stock_and_follows_pickup_workflow(): void
    {
        [$merchant, $food] = $this->seedFood(stock: 5);
        $customer = User::factory()->create(['role' => 'customer']);

        // Customer places order for qty 2
        Sanctum::actingAs($customer);
        $createRes = $this->postJson('/api/customer/orders', [
            'items' => [
                ['food_listing_id' => $food->id, 'quantity' => 2],
            ],
            'notes' => 'Less spicy please',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('order.total_amount', '40000.00');

        $this->assertEquals(3, $food->fresh()->stock);
        $orderId = $createRes->json('order.id');

        // Merchant transitions: pending -> accepted -> ready -> picked_up
        Sanctum::actingAs($merchant);

        // Invalid jump pending -> picked_up must fail
        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'picked_up'])
            ->assertStatus(422);

        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'accepted'])
            ->assertStatus(200)
            ->assertJsonPath('order.status', 'accepted');

        // Customer cannot cancel once accepted
        Sanctum::actingAs($customer);
        $this->patchJson("/api/customer/orders/{$orderId}/cancel")
            ->assertStatus(422);

        Sanctum::actingAs($merchant);
        $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'ready'])
            ->assertStatus(200)
            ->assertJsonPath('order.status', 'ready');

        $pickedUpRes = $this->patchJson("/api/merchant/orders/{$orderId}/status", ['status' => 'picked_up']);
        $pickedUpRes->assertStatus(200)
            ->assertJsonPath('order.status', 'picked_up');
        $this->assertNotNull($pickedUpRes->json('order.pickup_time'));
    }

    public function test_cannot_order_beyond_available_stock_or_expired_food(): void
    {
        [, $lowStockFood] = $this->seedFood(stock: 2);
        [, $expiredFood] = $this->seedFood(stock: 5, expired: true);
        $customer = User::factory()->create(['role' => 'customer']);

        Sanctum::actingAs($customer);

        // Over stock
        $this->postJson('/api/customer/orders', [
            'items' => [
                ['food_listing_id' => $lowStockFood->id, 'quantity' => 3],
            ],
        ])->assertStatus(422);
        $this->assertEquals(2, $lowStockFood->fresh()->stock);

        // Expired food
        $this->postJson('/api/customer/orders', [
            'items' => [
                ['food_listing_id' => $expiredFood->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);
    }

    public function test_cannot_mix_items_from_different_merchants(): void
    {
        [, $food1] = $this->seedFood(stock: 5);
        [, $food2] = $this->seedFood(stock: 5);
        $customer = User::factory()->create(['role' => 'customer']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/customer/orders', [
            'items' => [
                ['food_listing_id' => $food1->id, 'quantity' => 1],
                ['food_listing_id' => $food2->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        $this->assertEquals(5, $food1->fresh()->stock);
        $this->assertEquals(5, $food2->fresh()->stock);
    }

    public function test_cancelling_or_rejecting_pending_order_restores_stock(): void
    {
        [$merchant, $food] = $this->seedFood(stock: 5);
        $customer = User::factory()->create(['role' => 'customer']);
        $otherCustomer = User::factory()->create(['role' => 'customer']);

        Sanctum::actingAs($customer);
        $res1 = $this->postJson('/api/customer/orders', [
            'items' => [['food_listing_id' => $food->id, 'quantity' => 2]],
        ])->assertStatus(201);
        $this->assertEquals(3, $food->fresh()->stock);

        $orderId1 = $res1->json('order.id');

        // Another customer cannot view or cancel this order
        Sanctum::actingAs($otherCustomer);
        $this->getJson("/api/customer/orders/{$orderId1}")->assertStatus(404);
        $this->patchJson("/api/customer/orders/{$orderId1}/cancel")->assertStatus(404);

        // Owner cancels -> stock restored to 5
        Sanctum::actingAs($customer);
        $this->patchJson("/api/customer/orders/{$orderId1}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('order.status', 'cancelled');
        $this->assertEquals(5, $food->fresh()->stock);

        // Place another order and merchant rejects -> stock restored to 5
        $res2 = $this->postJson('/api/customer/orders', [
            'items' => [['food_listing_id' => $food->id, 'quantity' => 3]],
        ])->assertStatus(201);
        $this->assertEquals(2, $food->fresh()->stock);

        Sanctum::actingAs($merchant);
        $this->patchJson("/api/merchant/orders/{$res2->json('order.id')}/status", [
            'status' => 'rejected',
            'rejection_reason' => 'Store closed early',
        ])->assertStatus(200)
            ->assertJsonPath('order.status', 'rejected');

        $this->assertEquals(5, $food->fresh()->stock);
    }
}
