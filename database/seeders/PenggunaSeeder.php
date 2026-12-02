<?php

namespace Database\Seeders;

use App\Models\Pengguna;
use Illuminate\Database\Seeder;

class PenggunaSeeder extends Seeder
{
    public function run(): void
    {
        Pengguna::updateOrCreate(
            ['username' => 'pemilik'],
            [
                'id_pengguna' => 'USR001',
                'nama' => 'Pemilik Toko',
                'password' => env('SEED_OWNER_PASSWORD', 'password'),
                'role' => 'PEMILIK',
            ],
        );

        Pengguna::updateOrCreate(
            ['username' => 'kasir'],
            [
                'id_pengguna' => 'USR002',
                'nama' => 'Kasir Toko',
                'password' => env('SEED_CASHIER_PASSWORD', 'password'),
                'role' => 'KASIR',
            ],
        );
    }
}
