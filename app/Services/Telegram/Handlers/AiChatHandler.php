<?php

namespace App\Services\Telegram\Handlers;

use App\Ai\Agents\StudentAssistant;
use App\Ai\Chat\AnswerLinkGuard;
use App\Ai\Chat\AttachmentContext;
use App\Ai\Chat\CategoryContext;
use App\Ai\Chat\ChatAttachmentTextExtractor;
use App\Ai\Chat\SessionOwner;
use App\Ai\Chat\TelegramTurnContext;
use App\Ai\Chat\TurnClock;
use App\Jobs\AnnounceDeletedAiRequest;
use App\Jobs\ProcessTelegramMediaGroup;
use App\Models\Ai\ChatAttachment;
use App\Models\TelegramChatSetting;
use App\Services\Telegram\TelegramStreamingProgress;
use App\Services\TelegramMarkdownService;
use App\Settings\AiSettings;
use App\Support\LocalFile;
use App\Support\TelegramHtml;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\File;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\Error as ErrorEvent;
use Saad\AiKit\Conversations\ConversationOwnership;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Saad\AiKit\Conversations\ReplyText;
use Saad\AiKit\Safety\BudgetGuard;
use Saad\AiKit\Safety\KillSwitch;
use Telegram\Bot\Api;
use Telegram\Bot\Objects\Document;
use Telegram\Bot\Objects\Message;
use Telegram\Bot\Objects\PhotoSize;
use Throwable;

/**
 * The Telegram transport of the shared {@see StudentAssistant} — the same
 * agent, tools, and Arabic instructions as the web chat, replying in chats
 * where the assistant is activated.
 *
 * Layered gates, in order: ai-kit's kill switch (the AiSettings telegram
 * feature toggle plus the kit's cache switch) → the chat's
 * own activation row ({@see TelegramChatSetting}, default OFF — /ai_on) →
 * the explicit «سيك …» ask prefix on the message text/caption (the ONLY
 * invocation, in every chat type — the bot never answers plain chatter,
 * replies, or mentions) → per-CHAT rate limits (burst + operator daily
 * quota) → the daily spend budget via ai-kit's {@see BudgetGuard}.
 *
 * Conversation continuity is per chat: the laravel/ai conversation id lives
 * on the chat's settings row and /ai_new resets it. Photos and PDF documents
 * sent with a caption are downloaded, extracted through the budget-gated
 * {@see ChatAttachmentTextExtractor} (never into the public corpus), and
 * injected as context for that turn via {@see AttachmentContext}. Each turn is
 * also prefixed with {@see TelegramTurnContext} — sender/chat metadata that
 * wraps outside any attachment block, kept in the turn tail so prefix caching
 * survives.
 *
 * Every answered ask is then watched by {@see AnnounceDeletedAiRequest}: delete
 * the question after the assistant answered it and the bot posts the question's
 * text — and a mention of who asked — under its own answer.
 */
class AiChatHandler extends BaseHandler
{
    /** Usage feature label for Telegram assistant turns (ai-kit usage module). */
    protected const FEATURE = 'telegram';

    /** Telegram's hard per-message character limit. */
    protected const TELEGRAM_MESSAGE_LIMIT = 4096;

    /** Chars reserved per chunk for the expandable-blockquote wrapper tags. */
    protected const BLOCKQUOTE_OVERHEAD = 40;

    /** Burst limit: messages per minute per chat. */
    protected const BURST_LIMIT = 5;

    /**
     * Asks ONE member may send in a group per day. The chat-wide daily quota
     * alone let a single member spend a quarter of a group's turns on
     * chit-chat; this keeps the bot available to everyone else.
     */
    protected const GROUP_MEMBER_DAILY_LIMIT = 25;

    /**
     * How long, in hours, a member's group thread stays resumable. A group
     * question hours later is almost always a new topic, and replaying a stale
     * thread is how yesterday's «اليوم» used to leak into today's answers.
     */
    protected const GROUP_THREAD_IDLE_HOURS = 6;

    /**
     * Most photos/documents extracted from a single album. Bounds extraction
     * cost and the injected context size when a user sends many images at once.
     */
    protected const MAX_MEDIA_GROUP_IMAGES = 4;

    /**
     * How long to wait after an album's first part before running the turn, so
     * its siblings (delivered as separate updates) have time to land.
     */
    protected const MEDIA_GROUP_DEBOUNCE_SECONDS = 4;

    /** How long an album's buffered parts live in the cache, in seconds. */
    protected const MEDIA_GROUP_BUFFER_TTL = 120;

    /**
     * The explicit ask prefix: «سيك سؤالك…», with the legacy DeepSeekChatHandler
     * forms «اسال سيك …» / «اسأل سيك …» still honoured.
     */
    protected const ASK_PATTERN = '/^(?:(?:اسال|اسأل)\s+)?سيك\s+(.+)$/us';

    /**
     * Stateful handlers (using the BaseHandler state cache) whose pending
     * flows must win over the assistant for the user's next message.
     */
    protected const STATEFUL_HANDLERS = [
        PythonExecutionHandler::class,
        JavaExecutionHandler::class,
    ];

    public function __construct(
        Api $telegram,
        protected AiSettings $settings,
        protected KillSwitch $killSwitch,
        protected BudgetGuard $budget,
        protected ChatAttachmentTextExtractor $extractor,
        protected AttachmentContext $attachmentContext,
        protected CategoryContext $categoryContext,
        protected TelegramTurnContext $turnContext,
        protected AnswerLinkGuard $linkGuard,
        protected ConversationOwnership $ownership,
    ) {
        parent::__construct($telegram);
    }

    /**
     * Build the handler with its collaborators resolved from the container —
     * the single construction site shared by the update pipeline and the
     * media-group job (which build the {@see Api} client by hand).
     */
    public static function make(Api $telegram): self
    {
        return new self(
            $telegram,
            app(AiSettings::class),
            app(KillSwitch::class),
            app(BudgetGuard::class),
            app(ChatAttachmentTextExtractor::class),
            app(AttachmentContext::class),
            app(CategoryContext::class),
            app(TelegramTurnContext::class),
            app(AnswerLinkGuard::class),
            app(ConversationOwnership::class),
        );
    }

    public function handle(Message $message): void
    {
        if ($this->killSwitch->engaged(self::FEATURE)) {
            return;
        }

        $chatId = (int) $message->getChat()->getId();
        $chatSettings = TelegramChatSetting::forChat($chatId);

        if ($chatSettings === null || ! $chatSettings->ai_enabled) {
            return;
        }

        // An album's parts arrive as separate updates, only one carrying the
        // «سيك» caption. Buffer each part and let the debounced job run one
        // aggregated turn across all of them.
        if ($this->isMediaGroup($message)) {
            $this->bufferMediaGroupPart($message);

            return;
        }

        $prompt = $this->promptFrom($message);

        if ($prompt === null || $prompt === '') {
            return;
        }

        $source = $this->attachmentSource($message);

        $this->process($message, $chatSettings, $prompt, $source === null ? [] : [$source]);
    }

    /**
     * Run one aggregated turn for a Telegram media group (album). Called by
     * {@see ProcessTelegramMediaGroup} with the caption-bearing lead message
     * (reconstructed from its raw update) and every extractable photo/document
     * collected across the album.
     *
     * @param  array<int, array{file_id: string, filename: string, mime: string}>  $sources
     */
    public function handleMediaGroup(Message $leadMessage, array $sources, bool $truncated = false): void
    {
        if ($this->killSwitch->engaged(self::FEATURE)) {
            return;
        }

        $chatId = (int) $leadMessage->getChat()->getId();
        $chatSettings = TelegramChatSetting::forChat($chatId);

        if ($chatSettings === null || ! $chatSettings->ai_enabled) {
            return;
        }

        $prompt = $this->promptFrom($leadMessage);

        if ($prompt === null || $prompt === '') {
            return;
        }

        if ($truncated) {
            Log::info('Telegram AI album exceeded the image cap; extra images ignored', [
                'chat_id' => $chatId,
                'cap' => self::MAX_MEDIA_GROUP_IMAGES,
            ]);
        }

        $this->process($leadMessage, $chatSettings, $prompt, $sources);
    }

    /**
     * Run the assistant turn for a resolved ask: shared by the single-message
     * path and the aggregated media-group path. Extracts each attachment,
     * folds any that read into the prompt, and streams the reply. All gates
     * (pending flows, rate limits, budget) fire once, here.
     *
     * @param  array<int, array{file_id: string, filename: string, mime: string}>  $sources
     */
    protected function process(Message $message, TelegramChatSetting $chatSettings, string $prompt, array $sources): void
    {
        $chatId = (int) $message->getChat()->getId();
        $question = $prompt;

        if ($this->anotherHandlerAwaitsInput((int) $message->getFrom()->getId())) {
            return;
        }

        if (! $this->passesRateLimits($message, $chatId)) {
            return;
        }

        if ($this->budget->exceeded()) {
            $this->replyEphemeralInGroup($message, __('ai-kit::safety.budget_exceeded'));

            return;
        }

        $this->trackCommand($message, 'ai_chat');

        $hasAttachments = $sources !== [];

        $placeholder = $this->telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => $this->placeholderText($sources),
            'reply_to_message_id' => $message->getMessageId(),
        ]);

        /** @var Collection<int, ChatAttachment> $attachments */
        $attachments = collect();

        try {
            foreach ($sources as $source) {
                $attachment = $this->extractAttachment($message, $chatId, $source);

                if ($attachment !== null) {
                    $attachments->push($attachment);
                }
            }

            if ($hasAttachments && $attachments->isEmpty()) {
                $this->editMessage($chatId, $placeholder->getMessageId(), 'تعذر قراءة الملف — تأكد أنه صورة أو ملف PDF يحتوي نصاً مقروءاً، ثم أعد المحاولة.');

                return;
            }

            if ($attachments->isNotEmpty()) {
                $prompt = $this->attachmentContext->wrap($prompt, $attachments);
            }

            $prompt = $this->categoryContext->wrap($prompt, $question);
            $prompt = $this->turnContext->wrap($prompt, $message);
            $prompt = app(TurnClock::class)->wrap($prompt);

            $this->runAssistantTurn($message, $chatSettings, $prompt, $placeholder->getMessageId());
        } finally {
            $attachments->each(fn (ChatAttachment $attachment) => $attachment->delete());
        }
    }

    /**
     * The placeholder text while the turn is prepared: reading-file(s) when the
     * ask carries attachments, otherwise the generic processing notice.
     *
     * @param  array<int, array{file_id: string, filename: string, mime: string}>  $sources
     */
    protected function placeholderText(array $sources): string
    {
        if ($sources === []) {
            return 'جاري المعالجة…';
        }

        return count($sources) > 1 ? 'جاري قراءة الملفات…' : 'جاري قراءة الملف…';
    }

    /**
     * The user's ask for this turn: the message text (or the media caption)
     * when — and only when — it starts with the «سيك» ask prefix, which is
     * stripped. Anything else (plain chatter, /commands, other handlers'
     * commands, replies, mentions) is null: not an AI turn.
     */
    protected function promptFrom(Message $message): ?string
    {
        $raw = $message->getText() ?? $message->getCaption();
        $content = is_string($raw) ? trim($raw) : '';

        if ($content === '' || str_starts_with($content, '/')) {
            return null;
        }

        if (preg_match(self::ASK_PATTERN, $content, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Rate limits are PER CHAT (per conversation), not per user: a small
     * burst limit plus the operator's daily quota. When a window is
     * exhausted the chat gets ONE Arabic notice per window, then silence.
     */
    protected function passesRateLimits(Message $message, int $chatId): bool
    {
        $burstKey = 'telegram-ai-burst:'.$chatId;

        if (RateLimiter::attempts($burstKey) >= self::BURST_LIMIT) {
            $this->notifyLimitOnce(
                $message,
                'telegram-ai-burst-notice:'.$chatId,
                max(1, RateLimiter::availableIn($burstKey)),
                'رسائل كثيرة خلال وقت قصير — انتظر دقيقة ثم أعد المحاولة. ⏳',
            );

            return false;
        }

        $dailyKey = 'telegram-ai-daily:'.$chatId;
        $dailyLimit = max(1, $this->settings->per_conversation_rate_limit);

        if (RateLimiter::attempts($dailyKey) >= $dailyLimit) {
            $this->notifyLimitOnce(
                $message,
                'telegram-ai-daily-notice:'.$chatId,
                max(60, (int) now()->secondsUntilEndOfDay()),
                'وصلت هذه المحادثة إلى حدها اليومي من رسائل المساعد الذكي. عد غداً وسيسعدنا مساعدتك. 🌙',
            );

            return false;
        }

        $memberKey = null;

        if ($this->isGroupChat($message) && $message->getFrom() !== null) {
            $memberKey = 'telegram-ai-member-daily:'.$chatId.':'.$message->getFrom()->getId();

            if (RateLimiter::attempts($memberKey) >= self::GROUP_MEMBER_DAILY_LIMIT) {
                $this->notifyLimitOnce(
                    $message,
                    'telegram-ai-member-daily-notice:'.$chatId.':'.$message->getFrom()->getId(),
                    max(60, (int) now()->secondsUntilEndOfDay()),
                    'وصلت حدك اليومي من أسئلة المساعد في هذه المجموعة — نكمل بكرة إن شاء الله. 🌙',
                );

                return false;
            }
        }

        RateLimiter::hit($burstKey, 60);
        RateLimiter::hit($dailyKey, max(60, (int) now()->secondsUntilEndOfDay()));

        if ($memberKey !== null) {
            RateLimiter::hit($memberKey, max(60, (int) now()->secondsUntilEndOfDay()));
        }

        return true;
    }

    protected function notifyLimitOnce(Message $message, string $cacheKey, int $ttlSeconds, string $notice): void
    {
        if (Cache::add($cacheKey, true, $ttlSeconds)) {
            $this->replyEphemeralInGroup($message, $notice);
        }
    }

    /**
     * Run the turn against the shared assistant as a live stream, continuing
     * the chat's stored conversation. While the model works, the placeholder
     * message is edited with throttled plain-text progress (reasoning tail,
     * tool activity, the growing answer); the final formatted reply then
     * replaces it. Spend is metered automatically by ai-kit's usage module,
     * exactly like the web chat.
     */
    protected function runAssistantTurn(Message $message, TelegramChatSetting $chatSettings, string $prompt, int $placeholderMessageId): void
    {
        $chatId = (int) $chatSettings->chat_id;

        // ai-kit's usage module records the turn (exact provider cost,
        // tokens, timings) automatically; the label is all it needs.
        Context::add(config('ai-kit.usage.feature_context_key'), self::FEATURE);

        $isGroup = $this->isGroupChat($message);
        $owner = $this->ownerFor($message, $chatId);

        $agent = StudentAssistant::make();
        $conversationId = $isGroup
            ? $this->recentMemberConversationId($chatSettings, $owner)
            : $this->continuableConversationId($chatSettings, $owner);
        $agent = $conversationId !== null
            ? $agent->continue($conversationId, $owner)
            : $agent->forUser($owner);

        try {
            $response = $agent->stream($prompt);

            $progress = new TelegramStreamingProgress($this->telegram, $chatId, $placeholderMessageId);

            $failed = false;

            foreach ($response as $event) {
                if ($event instanceof ErrorEvent) {
                    $failed = true;

                    continue;
                }

                $progress->note($event);
            }

            if ($failed) {
                $this->editMessage($chatId, $placeholderMessageId, 'حدث خطأ أثناء توليد الرد. حاول مرة أخرى.');

                return;
            }

            // Groups resume per member (found by owner, not stored here); the
            // column keeps meaning "the private chat's thread".
            if (! $isGroup) {
                $chatSettings->update(['conversation_id' => $response->conversationId ?? $conversationId]);
            }

            $this->sendReply($chatId, $placeholderMessageId, $this->answerText($response));

            $this->watchForDeletedRequest($message, $placeholderMessageId);
        } catch (Throwable $exception) {
            report($exception);

            $this->editMessage($chatId, $placeholderMessageId, 'حدث خطأ أثناء توليد الرد. حاول مرة أخرى.');
        }
    }

    /**
     * Watch the answered ask: if the sender deletes it, the bot posts what was
     * asked and by whom under its own answer ({@see AnnounceDeletedAiRequest}).
     * The stored text is the message exactly as sent, «سيك» prefix and all.
     */
    protected function watchForDeletedRequest(Message $message, int $replyMessageId): void
    {
        $sender = $message->getFrom();

        if ($sender === null) {
            return;
        }

        $raw = $message->getText() ?? $message->getCaption();

        AnnounceDeletedAiRequest::watch(
            chatId: (int) $message->getChat()->getId(),
            requestMessageId: (int) $message->getMessageId(),
            replyMessageId: $replyMessageId,
            requestText: is_string($raw) ? trim($raw) : '',
            senderId: (int) $sender->getId(),
            senderName: trim(trim((string) $sender->getFirstName()).' '.trim((string) $sender->getLastName())),
            senderUsername: trim((string) $sender->getUsername()) ?: null,
            attachmentLabel: $this->attachmentLabel($message),
        );
    }

    /**
     * An Arabic label for the media the ask carried, for the deletion notice.
     */
    protected function attachmentLabel(Message $message): ?string
    {
        $photos = $message->getPhoto();

        if ($photos !== null && count($photos) > 0) {
            return 'صورة';
        }

        $document = $message->getDocument();

        if (! $document instanceof Document) {
            return null;
        }

        $filename = trim((string) ($document->fileName ?? ''));

        return $filename === '' ? 'ملف' : 'ملف: '.$filename;
    }

    /**
     * The reply a student sees: the kit's reply text (the turn's last step, so
     * narration before tool calls is dropped), link-guarded, never empty. An
     * empty turn's stored reply gets the same fallback, so the history the
     * model replays matches what the member was sent.
     */
    protected function answerText(StreamableAgentResponse $response): string
    {
        $text = trim($this->linkGuard->sanitize(ReplyText::of($response)));

        if ($text !== '') {
            return $text;
        }

        $store = app(ConversationStore::class);

        if ($response->assistantMessageId !== null && $store instanceof EncryptedConversationStore) {
            $store->rewriteReply($response->assistantMessageId, StudentAssistant::EMPTY_ANSWER);
        }

        return StudentAssistant::EMPTY_ANSWER;
    }

    protected function isGroupChat(Message $message): bool
    {
        return in_array(strtolower((string) $message->getChat()->getType()), ['group', 'supergroup'], true);
    }

    /**
     * Who owns this turn's thread. A private chat is one thread; in a group
     * every MEMBER gets their own, so one student's question, numbers or
     * «اليوم» never becomes another student's context.
     */
    protected function ownerFor(Message $message, int $chatId): SessionOwner
    {
        if (! $this->isGroupChat($message) || $message->getFrom() === null) {
            return new SessionOwner('telegram:'.$chatId);
        }

        return new SessionOwner('telegram:'.$chatId.':'.$message->getFrom()->getId());
    }

    /**
     * The member's latest group thread, if it is recent and was started
     * after the chat's last reset; otherwise a fresh thread begins.
     */
    protected function recentMemberConversationId(TelegramChatSetting $chatSettings, SessionOwner $owner): ?string
    {
        return Conversation::query()
            ->where('participant_type', SessionOwner::class)
            ->where('participant_id', $owner->id)
            ->where('updated_at', '>=', now()->subHours(self::GROUP_THREAD_IDLE_HOURS))
            ->when($chatSettings->history_reset_at !== null, fn ($query) => $query->where('created_at', '>=', $chatSettings->history_reset_at))
            ->orderByDesc('updated_at')
            ->value('id');
    }

    /**
     * Continue only a conversation that still exists and belongs to this
     * chat's owner key (ai-kit's ownership guard checks participant id AND
     * type); a pruned or foreign id starts a fresh thread.
     */
    protected function continuableConversationId(TelegramChatSetting $chatSettings, SessionOwner $owner): ?string
    {
        $conversationId = $chatSettings->conversation_id;

        if ($conversationId === null || $conversationId === '') {
            return null;
        }

        return $this->ownership->owns($conversationId, $owner->id, SessionOwner::class)
            ? $conversationId
            : null;
    }

    /**
     * Deliver the assistant's reply within Telegram's 4096-char limit. The
     * markdown is converted to Telegram HTML once, then chunked: the first
     * chunk edits the placeholder and the rest are sent as follow-up
     * messages, each falling back to plain text if Telegram rejects the
     * formatting. Every chunk is wrapped in an expandable blockquote so the
     * group sees a collapsed reply that expands on tap (each chunk collapses
     * independently, since a blockquote cannot span two messages).
     */
    protected function sendReply(int $chatId, int $placeholderMessageId, string $text): void
    {
        if ($text === '') {
            $this->editMessage($chatId, $placeholderMessageId, 'لم يتم الحصول على رد. حاول مرة أخرى.');

            return;
        }

        $formatter = new TelegramMarkdownService;
        $html = TelegramHtml::withoutQuotes($formatter->toTelegramHtml($this->withDisclaimer($text)));

        $chunks = array_map(
            fn (string $chunk): string => $this->collapse($chunk),
            $this->chunkForTelegram($html, self::TELEGRAM_MESSAGE_LIMIT - self::BLOCKQUOTE_OVERHEAD),
        );

        $this->editWithHtmlFallback($chatId, $placeholderMessageId, array_shift($chunks), $formatter);

        foreach ($chunks as $chunk) {
            $this->sendWithHtmlFallback($chatId, $chunk, $formatter);
        }
    }

    /**
     * Wrap a formatted chunk in an expandable blockquote. An empty chunk is
     * left as-is — Telegram rejects an empty blockquote.
     */
    protected function collapse(string $html): string
    {
        return $html === '' ? $html : '<blockquote expandable>'.$html.'</blockquote>';
    }

    /**
     * Append the shared "AI-generated, may be wrong" disclaimer as a trailing
     * italic line. Appended in code (never model-generated) so it is always
     * present, and — because it is added before chunking — it lands at the end
     * of the final message chunk.
     */
    protected function withDisclaimer(string $text): string
    {
        $disclaimer = trim((string) config('ai.assistant.disclaimer'));

        return $disclaimer === '' ? $text : $text."\n\n_".$disclaimer.'_';
    }

    /**
     * Split a long reply into <=4096-char chunks, preferring newline then
     * space boundaries so sentences stay whole.
     *
     * @return array<int, string>
     */
    protected function chunkForTelegram(string $text, ?int $limit = null): array
    {
        $limit ??= self::TELEGRAM_MESSAGE_LIMIT;
        $chunks = [];

        while (mb_strlen($text) > $limit) {
            $slice = mb_substr($text, 0, $limit);

            $breakAt = mb_strrpos($slice, "\n");

            if ($breakAt === false || $breakAt < (int) ($limit * 0.6)) {
                $breakAt = mb_strrpos($slice, ' ');
            }

            if ($breakAt === false || $breakAt < (int) ($limit * 0.6)) {
                $breakAt = $limit;
            }

            $chunks[] = trim(mb_substr($text, 0, $breakAt));
            $text = trim(mb_substr($text, $breakAt));
        }

        if ($text !== '') {
            $chunks[] = $text;
        }

        return $chunks === [] ? [''] : $chunks;
    }

    /**
     * Edit the placeholder with the formatted reply: HTML first, the same
     * text stripped to plain when Telegram rejects the formatting.
     */
    protected function editWithHtmlFallback(int $chatId, int $messageId, string $html, TelegramMarkdownService $formatter): void
    {
        try {
            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $html,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            return;
        } catch (Throwable) {
            // Fall through to plain text.
        }

        $this->editMessage($chatId, $messageId, $formatter->toPlainText($html));
    }

    protected function sendWithHtmlFallback(int $chatId, string $html, TelegramMarkdownService $formatter): void
    {
        try {
            $this->telegram->sendMessage([
                'chat_id' => $chatId,
                'text' => $html,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            return;
        } catch (Throwable) {
            // Fall through to plain text.
        }

        try {
            $this->telegram->sendMessage([
                'chat_id' => $chatId,
                'text' => $formatter->toPlainText($html),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Failed to send Telegram AI reply chunk', ['error' => $exception->getMessage()]);
        }
    }

    protected function editMessage(int $chatId, int $messageId, string $text): void
    {
        try {
            $this->telegram->editMessageText([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
            ]);
        } catch (Throwable $exception) {
            if (! str_contains($exception->getMessage(), 'message is not modified')) {
                Log::warning('Failed to edit Telegram AI message', ['error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * Whether this message is part of a Telegram media group (album).
     */
    protected function isMediaGroup(Message $message): bool
    {
        return trim((string) $message->getMediaGroupId()) !== '';
    }

    /**
     * Accumulate one album part into its group's buffer and, once, schedule the
     * debounced job that runs the aggregated turn. Each part contributes its
     * extractable file (if any); the part carrying the «سيك» caption also
     * records the raw lead message the turn is answered as.
     */
    protected function bufferMediaGroupPart(Message $message): void
    {
        $groupId = (string) $message->getMediaGroupId();
        $source = $this->attachmentSource($message);
        $lead = $this->promptFrom($message) !== null ? $message->getRawResponse() : null;

        try {
            Cache::lock(self::mediaGroupLockKey($groupId), 5)->block(3, function () use ($groupId, $source, $lead): void {
                $this->appendMediaGroupPart($groupId, $source, $lead);
            });
        } catch (LockTimeoutException) {
            // Under contention, fall back to a best-effort unlocked write rather
            // than dropping the part entirely.
            $this->appendMediaGroupPart($groupId, $source, $lead);
        }

        if (Cache::add(self::mediaGroupScheduledKey($groupId), true, self::MEDIA_GROUP_BUFFER_TTL)) {
            ProcessTelegramMediaGroup::dispatch($groupId)
                ->delay(now()->addSeconds(self::MEDIA_GROUP_DEBOUNCE_SECONDS));
        }
    }

    /**
     * The read-modify-write of a media group's buffer, run under a lock. Files
     * beyond {@see self::MAX_MEDIA_GROUP_IMAGES} are dropped and flagged so the
     * turn can note the truncation.
     *
     * @param  array{file_id: string, filename: string, mime: string}|null  $source
     * @param  array<string, mixed>|null  $lead
     */
    protected function appendMediaGroupPart(string $groupId, ?array $source, ?array $lead): void
    {
        $key = self::mediaGroupBufferKey($groupId);

        /** @var array{sources: array<int, array{file_id: string, filename: string, mime: string}>, lead: array<string, mixed>|null, truncated: bool} $buffer */
        $buffer = Cache::get($key, ['sources' => [], 'lead' => null, 'truncated' => false]);

        if ($source !== null) {
            if (count($buffer['sources']) < self::MAX_MEDIA_GROUP_IMAGES) {
                $buffer['sources'][] = $source;
            } else {
                $buffer['truncated'] = true;
            }
        }

        if ($lead !== null && $buffer['lead'] === null) {
            $buffer['lead'] = $lead;
        }

        Cache::put($key, $buffer, self::MEDIA_GROUP_BUFFER_TTL);
    }

    /** Cache key for a media group's buffered parts. */
    public static function mediaGroupBufferKey(string $groupId): string
    {
        return 'telegram-ai-album:'.$groupId;
    }

    /** Cache key for the once-per-group flag that elects the debounced job. */
    public static function mediaGroupScheduledKey(string $groupId): string
    {
        return 'telegram-ai-album-scheduled:'.$groupId;
    }

    /** Lock key serialising concurrent writes to one group's buffer. */
    protected static function mediaGroupLockKey(string $groupId): string
    {
        return 'telegram-ai-album-lock:'.$groupId;
    }

    /**
     * The turn's extractable media, if any: the largest photo size, or a
     * document with a PDF/image mime.
     *
     * @return array{file_id: string, filename: string, mime: string}|null
     */
    protected function attachmentSource(Message $message): ?array
    {
        $photos = $message->getPhoto();

        if ($photos !== null && count($photos) > 0) {
            /** @var PhotoSize $largest */
            $largest = collect($photos)->last();

            return [
                'file_id' => (string) $largest->fileId,
                'filename' => 'photo.jpg',
                'mime' => 'image/jpeg',
            ];
        }

        $document = $message->getDocument();

        if ($document instanceof Document) {
            $mime = (string) $document->mimeType;

            if ($mime === 'application/pdf' || str_starts_with($mime, 'image/')) {
                return [
                    'file_id' => (string) $document->fileId,
                    'filename' => (string) ($document->fileName ?? 'document'),
                    'mime' => $mime,
                ];
            }
        }

        return null;
    }

    /**
     * Download the media via getFile and run it through the budget-gated
     * chat extractor. The temporary ChatAttachment row (owner-keyed to this
     * chat, never the public corpus) is deleted after the turn — deletion
     * also removes the stored file.
     *
     * @param  array{file_id: string, filename: string, mime: string}  $source
     */
    protected function extractAttachment(Message $message, int $chatId, array $source): ?ChatAttachment
    {
        $attachment = null;

        try {
            $filename = 'telegram-'.uniqid().'-'.basename($source['filename']);
            $path = ChatAttachment::DIRECTORY.'/'.$filename;

            $disk = Storage::disk(ChatAttachment::DISK);

            $file = $this->telegram->getFile(['file_id' => $source['file_id']]);

            $download = LocalFile::temporary(pathinfo($source['filename'], PATHINFO_EXTENSION));
            $this->telegram->downloadFile($file, $download->path);
            $disk->putFileAs(ChatAttachment::DIRECTORY, new File($download->path), $filename);

            $attachment = ChatAttachment::query()->create([
                'session_id' => 'telegram:'.$chatId,
                'original_filename' => $source['filename'],
                'disk' => ChatAttachment::DISK,
                'path' => $path,
                'mime' => $source['mime'],
                'size' => $disk->exists($path) ? $disk->size($path) : null,
                'status' => ChatAttachment::STATUS_EXTRACTING,
            ]);

            $attachment->update([
                'extracted_markdown' => $this->extractor->extract($attachment),
                'status' => ChatAttachment::STATUS_READY,
            ]);

            return $attachment;
        } catch (Throwable $exception) {
            Log::warning('Telegram AI attachment extraction failed', [
                'chat_id' => $chatId,
                'error' => $exception->getMessage(),
            ]);

            $attachment?->delete();

            return null;
        }
    }

    /**
     * A pending stateful flow (page creation, login, code input, …) owns the
     * user's next message; the assistant stays quiet.
     */
    protected function anotherHandlerAwaitsInput(int $userId): bool
    {
        foreach (self::STATEFUL_HANDLERS as $handlerClass) {
            if (Cache::has(self::USER_STATE_CACHE_PREFIX.$handlerClass.':'.$userId)) {
                return true;
            }
        }

        $flowStateKeys = [
            config('app-cache.keys.telegram_page_mgmt_state', 'telegram_page_mgmt_state_').$userId,
            config('app-cache.keys.telegram_login_state', 'telegram_login_state_').$userId,
        ];

        foreach ($flowStateKeys as $key) {
            if (Cache::has($key)) {
                return true;
            }
        }

        return false;
    }
}
