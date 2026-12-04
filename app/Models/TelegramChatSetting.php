<?php

namespace App\Models;

use Database\Factories\TelegramChatSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Per-chat settings for the Telegram bot's AI assistant. One row per Telegram
 * chat (private, group, or supergroup); the assistant is inactive unless the
 * chat's row exists with ai_enabled=true. title/type are snapshots taken when
 * the chat toggled the assistant, for admin-panel visibility only.
 *
 * @property int $id
 * @property int $chat_id
 * @property bool $ai_enabled
 * @property string|null $title
 * @property string|null $type
 * @property string|null $enabled_by
 * @property string|null $conversation_id
 * @property Carbon|null $history_reset_at
 */
class TelegramChatSetting extends Model
{
    /** @use HasFactory<TelegramChatSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'chat_id',
        'ai_enabled',
        'title',
        'type',
        'enabled_by',
        'conversation_id',
        'history_reset_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'ai_enabled' => 'boolean',
            'history_reset_at' => 'datetime',
        ];
    }

    /**
     * Make the assistant start fresh in this chat: the private-chat thread is
     * dropped, and every per-sender group thread started before now is no
     * longer resumed.
     */
    public function forgetConversation(): void
    {
        $this->update([
            'conversation_id' => null,
            'history_reset_at' => now(),
        ]);
    }

    /**
     * The settings row for a chat, if any.
     */
    public static function forChat(int|string $chatId): ?self
    {
        return static::query()->where('chat_id', (int) $chatId)->first();
    }

    /**
     * Whether the AI assistant is activated for a chat.
     */
    public static function isAiEnabledForChat(int|string $chatId): bool
    {
        return static::query()
            ->where('chat_id', (int) $chatId)
            ->where('ai_enabled', true)
            ->exists();
    }
}
