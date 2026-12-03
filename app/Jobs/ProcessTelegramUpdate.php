<?php

namespace App\Jobs;

use App\Services\Logic\TruthTableGenerator;
use App\Services\Logic\TruthTableImageRenderer;
use App\Services\Numbers\BaseConversionImageRenderer;
use App\Services\Numbers\BaseConverter;
use App\Services\QuickResponseService;
use App\Services\Quiz\QuizAnswerRecorder;
use App\Services\Telegram\ContentParser;
use App\Services\Telegram\Handlers\AiChatHandler;
use App\Services\Telegram\Handlers\AiToggleHandler;
use App\Services\Telegram\Handlers\BaseConversionHandler;
use App\Services\Telegram\Handlers\EditLinkHandler;
use App\Services\Telegram\Handlers\HelpHandler;
use App\Services\Telegram\Handlers\InfoHandler;
use App\Services\Telegram\Handlers\InviteLinkHandler;
use App\Services\Telegram\Handlers\JavaExecutionHandler;
use App\Services\Telegram\Handlers\LoginHandler;
use App\Services\Telegram\Handlers\PageManagementHandler;
use App\Services\Telegram\Handlers\PrivateForwardHandler;
use App\Services\Telegram\Handlers\PythonExecutionHandler;
use App\Services\Telegram\Handlers\QuizLeaderboardHandler;
use App\Services\Telegram\Handlers\QuizMyScoreHandler;
use App\Services\Telegram\Handlers\QuizScoringHandler;
use App\Services\Telegram\Handlers\TeamAdminHandler;
use App\Services\Telegram\Handlers\TeamInfoHandler;
use App\Services\Telegram\Handlers\TeamJoinPickerHandler;
use App\Services\Telegram\Handlers\TeamMembershipHandler;
use App\Services\Telegram\Handlers\TeamMentionHandler;
use App\Services\Telegram\Handlers\TruthTableHandler;
use App\Services\Telegram\Handlers\UquccListHandler;
use App\Services\Telegram\Handlers\UquccSearchHandler;
use App\Services\Telegram\InviteTracker;
use App\Services\Telegram\PageReplyComposer;
use App\Services\Telegram\TelegramApi;
use App\Support\AnimationVideo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Api;
use Telegram\Bot\Objects\Update;

class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 1;

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 120;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $updateData  The update data as an array
     */
    public function __construct(
        public array $updateData
    ) {
        // Use dedicated queue for telegram updates to enable concurrent processing
        $this->onQueue('telegram');
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            $telegram = $this->makeTelegram();
            $update = new Update($this->updateData);

            $this->processUpdate($telegram, $update);
        } catch (\Exception $e) {
            Log::error('ProcessTelegramUpdate job failed', [
                'message' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
                'update_id' => $this->updateData['update_id'] ?? 'unknown',
            ]);
        }
    }

    /**
     * Build the Telegram API client used to answer this update.
     */
    protected function makeTelegram(): Api
    {
        return new TelegramApi(config('services.telegram.token'), false);
    }

    /**
     * Process a single Telegram update.
     */
    protected function processUpdate(Api $telegram, Update $update): void
    {
        // Handle membership changes (join/leave). Telegram only delivers these
        // when `chat_member` is in allowed_updates, and they are the only place
        // the invite link a member joined through is reported.
        if (isset($this->updateData['chat_member'])) {
            try {
                app(InviteTracker::class)->recordChatMemberUpdate($this->updateData['chat_member']);
            } catch (\Exception $e) {
                Log::error('Telegram chat member error', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
            }

            return;
        }

        // Handle quiz poll votes (non-anonymous quiz polls report each vote
        // as a poll_answer update carrying the voter and chosen option)
        $pollAnswer = $update->getPollAnswer();
        if ($pollAnswer instanceof \Telegram\Bot\Objects\PollAnswer) {
            try {
                app(QuizAnswerRecorder::class)->record($pollAnswer);
            } catch (\Exception $e) {
                Log::error('Telegram poll answer error', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
            }

            return;
        }

        // Handle callback queries (inline button presses), routed by data prefix
        $callbackQuery = $update->getCallbackQuery();
        if ($callbackQuery) {
            try {
                if (str_starts_with((string) $callbackQuery->getData(), TeamAdminHandler::CALLBACK_PREFIX)) {
                    (new TeamAdminHandler($telegram))->handleCallback($callbackQuery);
                } elseif (str_starts_with((string) $callbackQuery->getData(), TeamJoinPickerHandler::CALLBACK_PREFIX)) {
                    (new TeamJoinPickerHandler($telegram))->handleCallback($callbackQuery);
                } else {
                    $pageManagementHandler = new PageManagementHandler($telegram, app(ContentParser::class));
                    $pageManagementHandler->handleCallback($callbackQuery);
                }
            } catch (\Exception $e) {
                Log::error('Telegram callback error', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
            }

            return;
        }

        $message = $update->getMessage();

        if (! $message instanceof \Telegram\Bot\Objects\Message) {
            return;
        }

        // Ignore message edits. An `edited_message` update carries the original
        // message's id and date, and its object extends Message — so without this
        // guard, editing a month-old message re-runs every handler and makes the
        // bot reply to that old message as if it were brand new.
        if (isset($this->updateData['edited_message']) || isset($this->updateData['edited_channel_post'])) {
            return;
        }

        // Every handler acts for the person who sent the message. Channel posts
        // (and other sender-less messages) carry no `from`, so there is nobody
        // to act for — and handlers that read `getFrom()->getId()` would crash.
        $from = $message->getFrom();
        if ($from === null || $from->getIsBot()) {
            return;
        }

        // Initialize handlers
        $handlers = [
            new HelpHandler($telegram),
            new LoginHandler($telegram),
            new PageManagementHandler($telegram, app(ContentParser::class)),
            new EditLinkHandler($telegram),
            new UquccSearchHandler($telegram, app(QuickResponseService::class), app(PageReplyComposer::class), app(AnimationVideo::class)),
            new UquccListHandler($telegram),
            new PythonExecutionHandler($telegram),
            new JavaExecutionHandler($telegram),
            new TruthTableHandler($telegram, app(TruthTableGenerator::class), app(TruthTableImageRenderer::class)),
            new BaseConversionHandler($telegram, app(BaseConverter::class), app(BaseConversionImageRenderer::class)),
            new InfoHandler($telegram),
            new PrivateForwardHandler($telegram),
            new InviteLinkHandler($telegram),
            new AiToggleHandler($telegram),
            new QuizLeaderboardHandler($telegram),
            new QuizMyScoreHandler($telegram),
            new QuizScoringHandler($telegram),
            new TeamAdminHandler($telegram),
            new TeamJoinPickerHandler($telegram),
            new TeamMembershipHandler($telegram),
            new TeamInfoHandler($telegram),
            new TeamMentionHandler($telegram),
            // Last on purpose: the assistant only answers messages no other handler owns.
            AiChatHandler::make($telegram),
        ];

        foreach ($handlers as $handler) {
            try {
                $handler->handle($message);
            } catch (\Throwable $e) {
                // Throwable, not Exception: a PHP Error in one handler (a null
                // dereference, a TypeError) must not skip every handler after it.
                Log::error('Telegram handler error', [
                    'handler' => get_class($handler),
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
            }
        }
    }
}
