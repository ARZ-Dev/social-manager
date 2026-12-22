<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AI on/off and monthly limit per company, and a log of what the AI features cost. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('ai_enabled')->default(true);
            $table->decimal('ai_monthly_limit', 8, 2)->nullable(); // USD; null = config('assistant.monthly_limit')
        });

        Schema::table('assistant_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('company_id')->constrained()->nullOnDelete(); // who asked for it; null = automatic
        });

        // One row per answer or report. Separate from the questions: deleting a conversation must not free up allowance.
        Schema::create('assistant_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10); // chat | report
            $table->string('model', 60);
            $table->unsignedSmallInteger('requests')->default(0);
            $table->unsignedInteger('input_tokens')->default(0); // cached ones included
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 10, 6)->default(0); // USD, worked out from the token prices
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_usage');
        Schema::table('assistant_reports', fn (Blueprint $table) => $table->dropConstrainedForeignId('user_id'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['ai_enabled', 'ai_monthly_limit']));
    }
};
