<?php

namespace App\Ai\Chat;

use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Saad\AiKit\Conversations\EncryptedConversationStore;
use Throwable;

/**
 * The kit's encrypted conversation store, storing the ANSWER a streamed turn
 * gave rather than everything the model typed on the way.
 *
 * laravel/ai persists a streamed turn's text as every step's deltas joined,
 * so narration between tool calls («دعني أبحث…») was saved into history and
 * replayed on later turns, where the model copied the habit. This store runs
 * the turn's events through {@see NarrationFilter::text()} first, so history
 * and what the student saw agree, and stores {@see EMPTY_ANSWER} for a turn
 * that ended without any text (e.g. a tool loop that ran out of steps).
 */
class AnswerOnlyConversationStore extends EncryptedConversationStore
{
    /** What a turn that produced no text at all says instead of nothing. */
    public const EMPTY_ANSWER = 'ما قدرت أكمل الإجابة هالمرة. جرّب تعيد صياغة سؤالك بشكل أوضح أو أقصر.';

    public function storeAssistantMessage(string $conversationId, ?string $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response, ?Throwable $exception = null): ?string
    {
        if ($exception === null && $response instanceof StreamedAgentResponse && ! $prompt->hasApprovalDecisions()) {
            $answer = trim(app(NarrationFilter::class)->text($response->events));

            $response->text = $answer === '' ? self::EMPTY_ANSWER : $answer;
        }

        return parent::storeAssistantMessage($conversationId, $participantType, $participantId, $prompt, $response, $exception);
    }
}
