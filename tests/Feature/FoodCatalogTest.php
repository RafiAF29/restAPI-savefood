<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoodCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function createMerchant(): User
    {
        $merchant = User::factory()->create(['role' => 'merchant']);
        MerchantProfile::create([
            'user_id' => $merchant->id,
            'business_name' => 'Green Kitchen',
            'address' => 'Jl. Sudirman No. 1',
            'is_verified' => true,
        ]);
        return $merchant;
    }

    public function test_public_foods_only_returns_active_non_expired_in_stock_listings(): void
    {
        $merchant = $this->createMerchant();
        $bakery = FoodCategory::create(['name' => 'Bakery', 'icon' => 'bakery_dining']);
        $meals = FoodCategory::create(['name' => 'Meals', 'icon' => 'rice_bowl']);

        // Available
        $available = FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $bakery->id,
            'name' => 'Sourdough Loaf',
            'description' => 'Freshly baked',
            'original_price' => 40000,
            'discounted_price' => 20000,
            'stock' => 5,
            'pickup_deadline' => now()->addHours(4),
            'is_active' => true,
        ]);

        // Expired
        FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $bakery->id,
            'name' => 'Expired Croissant',
            'description' => 'Old',
            'original_price' => 30000,
            'discounted_price' => 10000,
            'stock' => 3,
            'pickup_deadline' => now()->subHour(),
            'is_active' => true,
        ]);

        // Out of stock
        FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $meals->id,
            'name' => 'Sold Out Bento',
            'description' => 'Gone',
            'original_price' => 50000,
            'discounted_price' => 25000,
            'stock' => 0,
            'pickup_deadline' => now()->addHours(4),
            'is_active' => true,
        ]);

        // Inactive
        FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $meals->id,
            'name' => 'Hidden Bowl',
            'description' => 'Hidden',
            'original_price' => 50000,
            'discounted_price' => 25000,
            'stock' => 4,
            'pickup_deadline' => now()->addHours(4),
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/foods');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'foods')
            ->assertJsonPath('foods.0.id', $available->id);

        // Search and category filters
        $this->getJson('/api/foods?search=Sourdough')
            ->assertStatus(200)
            ->assertJsonCount(1, 'foods');

        $this->getJson("/api/foods?category_id={$meals->id}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'foods');
    }

    public function test_categories_and_food_detail_endpoints(): void
    {
        $merchant = $this->createMerchant();
        $category = FoodCategory::create(['name' => 'Desserts', 'icon' => 'cake']);

        $food = FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $category->id,
            'name' => 'Tiramisu Box',
            'description' => 'Rich dessert',
            'original_price' => 100000,
            'discounted_price' => 40000,
            'stock' => 2,
            'pickup_deadline' => now()->addHours(3),
            'is_active' => true,
        ]);

        $this->getJson('/api/categories')
            ->assertStatus(200)
            ->assertJsonPath('categories.0.food_listings_count', 1);

        $this->getJson('/api/foods/featured')
            ->assertStatus(200)
            ->assertJsonCount(1, 'foods');

        $this->getJson("/api/foods/{$food->id}")
            ->assertStatus(200)
            ->assertJsonPath('food.discount_percentage', 60)
            ->assertJsonPath('food.is_expired', false);
    }
}
