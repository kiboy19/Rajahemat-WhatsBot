<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        User::query()->firstOrCreate(
            ['email' => 'owner@rajahemat.id'],
            [
                'name' => 'Pemilik Rajahemat',
                'password' => 'rajahemat123',
                'role' => User::ROLE_OWNER,
                'is_active' => true,
            ],
        );
    }
}
