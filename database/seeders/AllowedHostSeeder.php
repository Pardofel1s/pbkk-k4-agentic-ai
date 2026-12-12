<?php

namespace Database\Seeders;

use App\Models\AllowedHost;
use Illuminate\Database\Seeder;

class AllowedHostSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('llm.allowed_hosts', []) as $value) {
            $host = AllowedHost::normalize($value);

            if (AllowedHost::isValidHost($host)) {
                AllowedHost::query()->firstOrCreate(['host' => $host], ['is_active' => true]);
            }
        }
    }
}
