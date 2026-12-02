<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'phone' => '081234567890',
            'role' => 'customer',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'user' => ['id', 'name', 'email', 'role'],
                'token',
            ])
            ->assertJsonPath('user.role', 'customer');

        $this->assertDatabaseHas('users', [
            'email' => 'budi@example.com',
            'role' => 'customer',
        ]);
    }

    public function test_merchant_registration_creates_merchant_profile(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Siti Bakery',
            'email' => 'siti@bakery.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'phone' => '081999888777',
            'role' => 'merchant',
            'business_name' => 'Siti Artisan Bakery',
            'business_description' => 'Fresh daily pastries',
            'address' => 'Jl. Asia Afrika No. 12',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('user.role', 'merchant')
            ->assertJsonPath('user.merchant_profile.business_name', 'Siti Artisan Bakery');

        $this->assertDatabaseHas('merchant_profiles', [
            'business_name' => 'Siti Artisan Bakery',
            'is_verified' => false,
        ]);
    }

    public function test_user_cannot_register_as_admin(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Fake Admin',
            'email' => 'fake@admin.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
    }

    public function test_user_can_login_with_valid_credentials_and_fetch_profile(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'secret123',
            'role' => 'customer',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'user@example.com',
            'password' => 'secret123',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $token = $loginResponse->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/user')
            ->assertStatus(200)
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'secret123',
            'role' => 'customer',
        ]);

        $this->postJson('/api/login', [
            'email' => 'user@example.com',
            'password' => 'wrongpass',
        ])->assertStatus(422);
    }

    public function test_logout_revokes_access_token(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertStatus(200);

        $this->assertCount(0, $user->fresh()->tokens);
    }
}
