<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_with_username_and_password(): void
    {
        Pengguna::create([
            'id_pengguna' => 'USR001',
            'nama' => 'Pemilik Toko',
            'username' => 'pemilik',
            'password' => Hash::make('password-rahasia'),
            'role' => 'PEMILIK',
        ]);

        $response = $this->post(route('login.store'), [
            'username' => 'pemilik',
            'password' => 'password-rahasia',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(Pengguna::first());
    }

    public function test_invalid_login_is_rejected(): void
    {
        $response = $this->from(route('login'))->post(route('login.store'), [
            'username' => 'tidak-ada',
            'password' => 'salah',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_only_owner_can_open_user_management_route(): void
    {
        $cashier = Pengguna::create([
            'id_pengguna' => 'USR002',
            'nama' => 'Kasir Toko',
            'username' => 'kasir',
            'password' => Hash::make('password'),
            'role' => 'KASIR',
        ]);

        $this->actingAs($cashier)->get(route('pengguna.index'))->assertForbidden();

        $owner = Pengguna::create([
            'id_pengguna' => 'USR003',
            'nama' => 'Pemilik Toko',
            'username' => 'pemilik-2',
            'password' => Hash::make('password'),
            'role' => 'PEMILIK',
        ]);

        $this->actingAs($owner)->get(route('pengguna.index'))->assertRedirect(route('dashboard'));
    }
}
