<?php

namespace App\Ai\Chat;

use Generator;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;

/**
 * Keeps the model's "working out loud" out of the answer a student reads.
 *
 * Between tool calls the model often writes a line such as «دعني أبحث في
 * الدليل…» or «خليني أقرأ الصفحة…», and sometimes a whole draft answer it
 * then re-researches. laravel/ai concatenates every step's text, so those lines
 * reached students (up to seven in one reply) and, once stored, taught the
 * model to keep doing it. The rule this class applies: text that is followed
 * by a tool call — before any more text — was narration, not the answer.
 *
 * Two views of the same rule:
 *
 *  - {@see stream()} for live delivery: each text run is held until it is
 *    either cut by a tool call (dropped) or grows past {@see HOLD_CHARS}
 *    (released and streamed normally). Narration is short, so the hold costs
 *    the visible answer at most a sentence of latency.
 *  - {@see text()} for what is stored and sent as a whole (conversation
 *    history, Telegram): every run cut by a tool call is dropped, whatever
 *    its length, so a re-researched draft never appears twice.
 *
 * When filtering would leave nothing (the model answered, then called a tool
 * and said nothing more), the unfiltered text is kept — an answer with a stray
 * narration line beats no answer.
 */
class NarrationFilter
{
    /** Longest held run, in characters, before it is treated as the answer. */
    public const HOLD_CHARS = 280;

    /**
     * The stream with tool-preceding narration removed.
     *
     * @param  iterable<StreamEvent>  $events
     * @return Generator<StreamEvent>
     */
    public function stream(iterable $events): Generator
    {
        /** @var list<TextDelta> $held */
        $held = [];
        $heldChars = 0;
        $releasing = false;

        foreach ($events as $event) {
            if ($event instanceof TextDelta) {
                if ($releasing) {
                    yield $event;

                    continue;
                }

                $held[] = $event;
                $heldChars += mb_strlen($event->delta);

                if ($heldChars > self::HOLD_CHARS) {
                    yield from $held;

                    $held = [];
                    $heldChars = 0;
                    $releasing = true;
                }

                continue;
            }

            if ($event instanceof ToolCall) {
                $held = [];
                $heldChars = 0;
                $releasing = false;
            }

            yield $event;
        }

        yield from $held;
    }

    /**
     * The answer text with every tool-preceding run removed: only what the
     * model wrote after its last tool call survives.
     *
     * @param  iterable<StreamEvent>  $events
     */
    public function text(iterable $events): string
    {
        $all = '';
        $sinceLastTool = '';

        foreach ($events as $event) {
            if ($event instanceof TextDelta) {
                $all .= $event->delta;
                $sinceLastTool .= $event->delta;
            } elseif ($event instanceof ToolCall) {
                $sinceLastTool = '';
            }
        }

        return trim($sinceLastTool) === '' ? $all : $sinceLastTool;
    }
}
