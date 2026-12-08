<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asasflow_user_scopes')) {
            return;
        }

        Schema::create('asasflow_user_scopes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('scope_type', 64)->index();
            $table->unsignedBigInteger('scope_id')->index();
            $table->boolean('is_primary')->default(true);
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'user_id', 'scope_type', 'scope_id'],
                'asasflow_user_scopes_unique'
            );
            $table->index(['user_id', 'scope_type'], 'asasflow_user_scopes_user_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asasflow_user_scopes');
    }
};
