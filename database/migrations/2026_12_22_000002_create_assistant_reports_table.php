<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AI-written weekly reports, one per company and week. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('week_start'); // a Monday
            $table->mediumText('answer')->nullable();
            $table->json('figures')->nullable();             // the week's figures, as shown above the text
            $table->string('status', 10)->default('queued'); // queued | running | done | failed
            $table->string('step', 60)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedTinyInteger('tries')->default(0); // automatic tries
            $table->timestamp('data_fetched_at')->nullable(); // oldest last fetch of the accounts used
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_reports');
    }
};
