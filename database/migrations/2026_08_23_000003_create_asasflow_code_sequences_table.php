<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asasflow_code_sequences')) {
            return;
        }

        Schema::create('asasflow_code_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0)->index();
            $table->string('scope_key', 150);
            $table->string('prefix', 50);
            $table->string('period', 30)->default('all');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'scope_key', 'period'], 'asasflow_code_seq_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asasflow_code_sequences');
    }
};
