<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('resident_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resident_id')->constrained('residents');
            $table->foreignId('pass_slip_id')->nullable()->constrained('pass_slips');
            $table->timestamp('departed_at')->useCurrent();
            $table->timestamp('returned_at')->nullable();
            $table->string('notes')->default('None');
            $table->string('proof_image')->nullable();
            $table->foreignId('time_out_approver')->constrained('users');
            $table->foreignId('time_in_approver')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Schema::dropIfExists('attendance_logs');
        Schema::dropIfExists('resident_logs');
    }
};
