<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_as_cultivator(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name'                  => 'Petani Selada',
            'email'                 => 'cultivator@lettuce.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
            'role'                  => 'cultivator',
            'phone'                 => '08123456789',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'nama', 'email', 'role'],
                    'token',
                    'token_type',
                ],
            ]);

        $this->assertDatabaseHas('pengguna', [
            'email' => 'cultivator@lettuce.com',
            'role'  => Pengguna::PERAN_PEMBUDIDAYA,
        ]);
    }

    public function test_user_can_register_as_buyer(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'nama'                  => 'Pembeli Selada',
            'email'                 => 'buyer@lettuce.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
            'role'                  => 'buyer',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', Pengguna::PERAN_PEMBELI);
    }

    public function test_user_can_login(): void
    {
        $user = Pengguna::factory()->create([
            'email'         => 'test@lettuce.com',
            'password_hash' => bcrypt('password123'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email'    => 'test@lettuce.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['user', 'token'],
            ]);
    }

    public function test_authenticated_user_can_get_profile(): void
    {
        $user = Pengguna::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/profile');

        $response->assertStatus(200)
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_login_returns_specific_errors_for_email_and_password(): void
    {
        Pengguna::factory()->create([
            'email'         => 'petani@lettuce.com',
            'password_hash' => bcrypt('password123'),
        ]);

        // Email tidak terdaftar
        $this->postJson('/api/v1/auth/login', [
            'email'    => 'salah@lettuce.com',
            'password' => 'password123',
        ])->assertStatus(422)
          ->assertJsonPath('errors.email.0', 'Email belum terdaftar. Silakan registrasi terlebih dahulu.')
          ->assertJsonMissingPath('errors.password');

        // Email benar, password salah
        $this->postJson('/api/v1/auth/login', [
            'email'    => 'petani@lettuce.com',
            'password' => 'passwordsalah',
        ])->assertStatus(422)
          ->assertJsonPath('errors.password.0', 'Password yang diinputkan tidak sesuai.')
          ->assertJsonMissingPath('errors.email');
    }

    public function test_cultivator_and_buyer_can_update_email_via_profile(): void
    {
        $cultivator = Pengguna::factory()->create([
            'email'         => 'petani.lama@lettuce.com',
            'role'          => Pengguna::PERAN_PEMBUDIDAYA,
            'password_hash' => bcrypt('password123'),
        ]);

        // Pembudidaya menggunakan POST + _method=PUT (seperti di profil.js)
        $this->actingAs($cultivator, 'sanctum')
            ->post('/api/v1/profile', [
                '_method'    => 'PUT',
                'nama'       => 'Petani Baru',
                'email'      => 'petani.baru@lettuce.com',
                'no_telepon' => '081234567890',
            ], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'petani.baru@lettuce.com');

        $this->assertDatabaseHas('pengguna', [
            'id_pengguna' => $cultivator->id_pengguna,
            'email'       => 'petani.baru@lettuce.com',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email'    => 'petani.baru@lettuce.com',
            'password' => 'password123',
        ])->assertStatus(200);

        $buyer = Pengguna::factory()->create([
            'email'         => 'pembeli.lama@lettuce.com',
            'role'          => Pengguna::PERAN_PEMBELI,
            'password_hash' => bcrypt('password123'),
        ]);

        // Pembeli menggunakan PUT JSON (seperti di profil-pembeli.js)
        $this->actingAs($buyer, 'sanctum')
            ->putJson('/api/v1/profile', [
                'nama'       => 'Pembeli Baru',
                'email'      => 'pembeli.baru@lettuce.com',
                'no_telepon' => '081298765432',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'pembeli.baru@lettuce.com');

        $this->assertDatabaseHas('pengguna', [
            'id_pengguna' => $buyer->id_pengguna,
            'email'       => 'pembeli.baru@lettuce.com',
        ]);

        // Tetap boleh simpan profil tanpa mengubah email sendiri
        $this->actingAs($buyer, 'sanctum')
            ->putJson('/api/v1/profile', [
                'nama'       => 'Pembeli Tetap',
                'email'      => 'pembeli.baru@lettuce.com',
                'no_telepon' => '081298765432',
            ])
            ->assertStatus(200);

        // Tidak boleh memakai email yang sudah digunakan pengguna lain
        $this->actingAs($buyer, 'sanctum')
            ->putJson('/api/v1/profile', [
                'nama'       => 'Pembeli Duplikat',
                'email'      => 'petani.baru@lettuce.com',
                'no_telepon' => '081298765432',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }
}
