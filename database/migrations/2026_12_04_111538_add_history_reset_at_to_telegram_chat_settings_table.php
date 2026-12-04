<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Group chats now keep one assistant thread per SENDER instead of one
     * shared thread, so "forget the conversation" can no longer be a single
     * nulled id: threads started before this moment are simply not resumed.
     */
    public function up(): void
    {
        Schema::table('telegram_chat_settings', function (Blueprint $table) {
            $table->timestamp('history_reset_at')->nullable()->after('conversation_id');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_chat_settings', function (Blueprint $table) {
            $table->dropColumn('history_reset_at');
        });
    }
};
