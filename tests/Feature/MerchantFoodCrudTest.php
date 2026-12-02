<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MerchantFoodCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cannot_access_merchant_endpoints(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        Sanctum::actingAs($customer);

        $this->getJson('/api/merchant/dashboard')->assertStatus(403);
        $this->postJson('/api/merchant/foods', [])->assertStatus(403);
    }

    public function test_merchant_can_create_update_toggle_and_delete_food(): void
    {
        $merchant = User::factory()->create(['role' => 'merchant']);
        MerchantProfile::create([
            'user_id' => $merchant->id,
            'business_name' => 'Warung Eco',
            'address' => 'Jl. Merdeka 5',
            'is_verified' => true,
        ]);
        $category = FoodCategory::create(['name' => 'Bakery', 'icon' => 'bakery_dining']);

        Sanctum::actingAs($merchant);

        // Create
        $createRes = $this->postJson('/api/merchant/foods', [
            'category_id' => $category->id,
            'name' => 'Brioche Bun',
            'description' => 'Warm sweet bun',
            'original_price' => 30000,
            'discounted_price' => 15000,
            'stock' => 10,
            'pickup_deadline' => now()->addHours(5)->toIso8601String(),
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('food.name', 'Brioche Bun');

        $foodId = $createRes->json('food.id');

        // Dashboard reflects 1 active listing
        $this->getJson('/api/merchant/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('stats.active_listings', 1);

        // Update
        $this->postJson("/api/merchant/foods/{$foodId}", [
            'name' => 'Brioche Pack',
            'stock' => 4,
        ])->assertStatus(200)
            ->assertJsonPath('food.name', 'Brioche Pack')
            ->assertJsonPath('food.stock', 4);

        // Toggle active
        $this->patchJson("/api/merchant/foods/{$foodId}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('food.is_active', false);

        // Delete
        $this->deleteJson("/api/merchant/foods/{$foodId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('food_listings', ['id' => $foodId]);
    }

    public function test_merchant_cannot_create_food_with_discounted_price_above_original(): void
    {
        $merchant = User::factory()->create(['role' => 'merchant']);
        $category = FoodCategory::create(['name' => 'Snacks', 'icon' => 'cookie']);

        Sanctum::actingAs($merchant);

        $this->postJson('/api/merchant/foods', [
            'category_id' => $category->id,
            'name' => 'Overpriced Snack',
            'description' => 'Invalid discount',
            'original_price' => 10000,
            'discounted_price' => 25000,
            'stock' => 5,
            'pickup_deadline' => now()->addHours(3)->toIso8601String(),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['discounted_price']);
    }

    public function test_merchant_cannot_modify_other_merchants_food(): void
    {
        $merchant1 = User::factory()->create(['role' => 'merchant']);
        $merchant2 = User::factory()->create(['role' => 'merchant']);
        $category = FoodCategory::create(['name' => 'Drinks', 'icon' => 'local_cafe']);

        $food = FoodListing::create([
            'merchant_id' => $merchant1->id,
            'category_id' => $category->id,
            'name' => 'Matcha Latte',
            'description' => 'Cold matcha',
            'original_price' => 25000,
            'discounted_price' => 12000,
            'stock' => 5,
            'pickup_deadline' => now()->addHours(3),
            'is_active' => true,
        ]);

        Sanctum::actingAs($merchant2);

        $this->postJson("/api/merchant/foods/{$food->id}", ['name' => 'Hijacked'])
            ->assertStatus(404);
        $this->deleteJson("/api/merchant/foods/{$food->id}")
            ->assertStatus(404);
    }
}
