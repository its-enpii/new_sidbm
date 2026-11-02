<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.tenant_connection', 'tenant'));
    }

    public function up(): void
    {
        $this->schema()->create('whatsapp_messages', function (Blueprint $table): void {
            $table->bigIncrements('row_id');
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('instance_id')->nullable();
            $table->string('phone_number', 30);
            $table->string('message_type', 30)->default('text');
            $table->text('content');
            $table->string('status', 20)->default('sent');
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index(['tenant_id', 'status', 'created_at'], 'ix_whatsapp_messages_tenant_status_created');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists('whatsapp_messages');
    }
};
