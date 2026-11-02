<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // Control-plane `applications` harus ada lebih dulu: barisnya
            // dirujuk FK `application_id` di plans/subscriptions/licenses/
            // invoices/tenant_applications dan di-resolve SubscriptionGateService.
            ApplicationSeeder::class,
            UserSeeder::class,
        ]);
    }
}
