<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_change_logs', function (Blueprint $table) {
            $table->id();
            // 変更した人（操作者）
            $table->foreignId('causer_id')->nullable()->constrained('users')->nullOnDelete();
            // 変更された対象ユーザー（誰のシフトか）
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // 対象のシフト日
            $table->date('shift_date');
            // 変更前/変更後の状態: none / day / night / leave
            $table->string('from_state', 16)->nullable();
            $table->string('to_state', 16)->nullable();
            // どの操作で変更されたか: manual / auto_register / auto_register_selected / clear_selected / mark_break
            $table->string('source', 32)->nullable();
            // 後から追記できるメモ
            $table->text('memo')->nullable();
            $table->foreignId('memo_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('memo_updated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'shift_date']);
            $table->index('causer_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_change_logs');
    }
};
