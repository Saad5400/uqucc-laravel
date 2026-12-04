<?php

namespace App\Providers;

use App\Ai\Chat\AnswerOnlyConversationStore;
use App\Ai\Chat\NarrationFilter;
use App\Ai\Corpus\ArabicTextNormalizer;
use App\Ai\KitSafetySettings;
use App\Models\Page;
use App\Observers\PageCorpusObserver;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Contracts\ConversationStore;
use Saad\AiKit\Safety\SafetySettings;

/**
 * Wires the AI backbone. Kept separate from AppServiceProvider so all AI
 * plumbing lives in one reviewable place.
 *
 * The "openrouter" driver override (exact usage.cost capture for spend
 * attribution, reasoning-delta re-emission for "thinking" streams, retries,
 * final-step tool withholding) now comes from saad/ai-kit's Gateway module —
 * see Saad\AiKit\Gateway\GatewayServiceProvider and config/ai-kit.php.
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ArabicTextNormalizer::class);

        // ai-kit's kill switch and budget guard read the operator's
        // AiSettings through this adapter instead of static config.
        $this->app->singleton(SafetySettings::class, KitSafetySettings::class);

        $this->app->singleton(NarrationFilter::class);

        // Overrides the kit's encrypted store (registered earlier, by the
        // package provider) with the subclass that stores the answer without
        // the model's between-tool narration. Same opt-out flag as the kit.
        if ($this->app['config']->get('ai-kit.conversations.encrypt', true) === true) {
            $this->app->singleton(ConversationStore::class, fn ($app) => new AnswerOnlyConversationStore(
                $app['config']->get('ai.conversations.connection'),
            ));
        }
    }

    /**
     * The corpus-sync observer is registered HERE — not in Page::booted() —
     * so the Page model stays free of AI concerns and the whole integration
     * remains removable from this one provider.
     */
    public function boot(): void
    {
        Page::observe(PageCorpusObserver::class);
    }
}
