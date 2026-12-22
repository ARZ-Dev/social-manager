<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AI assistant: each user's conversations about a company, and the questions with their answers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->timestamps();
            $table->index(['user_id', 'company_id', 'updated_at']);
        });

        Schema::create('assistant_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            $table->mediumText('answer')->nullable();
            $table->string('status', 10)->default('queued'); // queued | running | done | failed
            $table->string('step', 60)->nullable();          // what it's looking up now
            $table->string('error', 500)->nullable();
            $table->json('sources')->nullable();             // lookups used: label, period
            $table->timestamp('data_fetched_at')->nullable(); // oldest last fetch of the accounts used
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_questions');
        Schema::dropIfExists('assistant_conversations');
    }
};
