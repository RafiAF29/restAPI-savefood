<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\FoodListing;
use App\Models\MerchantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_users_cannot_access_admin_routes(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        Sanctum::actingAs($customer);
        $this->getJson('/api/admin/dashboard')->assertStatus(403);

        $merchant = User::factory()->create(['role' => 'merchant']);
        Sanctum::actingAs($merchant);
        $this->getJson('/api/admin/merchants')->assertStatus(403);
    }

    public function test_admin_can_verify_merchants_moderate_foods_and_manage_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);
        $merchant = User::factory()->create(['role' => 'merchant']);

        MerchantProfile::create([
            'user_id' => $merchant->id,
            'business_name' => 'New Bakery',
            'address' => 'Jl. Kebon Sirih',
            'is_verified' => false,
        ]);

        $category = FoodCategory::create(['name' => 'Bakery', 'icon' => 'bakery_dining']);
        $food = FoodListing::create([
            'merchant_id' => $merchant->id,
            'category_id' => $category->id,
            'name' => 'Day Old Bread',
            'description' => 'Soft bread',
            'original_price' => 20000,
            'discounted_price' => 10000,
            'stock' => 4,
            'pickup_deadline' => now()->addHours(4),
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        // Dashboard stats
        $this->getJson('/api/admin/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('stats.total_users', 4)
            ->assertJsonPath('stats.unverified_merchants', 1)
            ->assertJsonPath('stats.active_listings', 1);

        // Verify merchant
        $this->patchJson("/api/admin/merchants/{$merchant->id}/verify", [
            'is_verified' => true,
        ])->assertStatus(200)
            ->assertJsonPath('merchant.merchant_profile.is_verified', true);

        // Toggle & delete food listing
        $this->patchJson("/api/admin/foods/{$food->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('food.is_active', false);

        $this->deleteJson("/api/admin/foods/{$food->id}")
            ->assertStatus(200);
        $this->assertDatabaseMissing('food_listings', ['id' => $food->id]);

        // Cannot delete self or other admin
        $this->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(422);
        $this->deleteJson("/api/admin/users/{$otherAdmin->id}")->assertStatus(403);

        // Can delete customer
        $this->deleteJson("/api/admin/users/{$customer->id}")->assertStatus(200);
        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }
}
