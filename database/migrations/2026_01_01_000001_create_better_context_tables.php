<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('better_context_tags', function (Blueprint $table) {
            $table->id();
            $table->string('scope');
            $table->unsignedInteger('ordinal');
            $table->string('part')->default('text');
            $table->string('kind');
            $table->string('fingerprint', 16);
            $table->string('status')->default('active');
            $table->string('drop_mode')->nullable();
            $table->text('original')->nullable();
            $table->string('tool_call_id')->nullable();
            $table->unsignedInteger('arc_ordinal')->nullable();
            $table->timestamps();

            $table->unique(['scope', 'ordinal', 'part', 'fingerprint']);
        });

        Schema::create('better_context_pending_ops', function (Blueprint $table) {
            $table->id();
            $table->string('scope');
            $table->unsignedBigInteger('tag_id');
            $table->string('operation')->default('drop');
            $table->boolean('force_full')->default(false);
            $table->timestamps();

            $table->unique(['scope', 'tag_id', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('better_context_pending_ops');
        Schema::dropIfExists('better_context_tags');
    }
};
