<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PenggunaPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_page_uses_full_width_list_and_modals(): void
    {
        $owner = Pengguna::create([
            'id_pengguna' => 'USR001',
            'nama' => 'Pemilik Toko',
            'username' => 'pemilik',
            'password' => 'password-rahasia',
            'role' => 'PEMILIK',
        ]);

        $this->actingAs($owner)->get(route('pengguna.index'))
            ->assertOk()
            ->assertSee('pengguna-data-panel', false)
            ->assertSee('data-user-form-open', false)
            ->assertSee('data-user-detail-open', false)
            ->assertSee('data-user-form-modal', false)
            ->assertSee('data-user-detail-modal', false);
    }

    public function test_edit_page_opens_user_form_with_existing_values(): void
    {
        $owner = Pengguna::create([
            'id_pengguna' => 'USR001',
            'nama' => 'Pemilik Toko',
            'username' => 'pemilik',
            'password' => 'password-rahasia',
            'role' => 'PEMILIK',
        ]);

        $this->actingAs($owner)->get(route('pengguna.edit', $owner))
            ->assertOk()
            ->assertSee('Edit pengguna')
            ->assertSee('value="Pemilik Toko"', false)
            ->assertSee('value="pemilik"', false)
            ->assertSee('kosongkan jika tidak diubah');
    }
}
