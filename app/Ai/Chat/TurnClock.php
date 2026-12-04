<?php

namespace App\Ai\Chat;

use App\Support\HijriDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Stamps every assistant turn with the current date and time.
 *
 * The assistant used to learn "today" only by calling date_time — which it
 * mostly didn't. In a Telegram group it lifted «اليوم» from an earlier reply
 * instead, so countdowns («كم باقي على الإجازة») ran days stale for days at a
 * time. Handing the date in costs a line per turn and removes the guess.
 *
 * Like {@see TelegramTurnContext} the block lives in the TURN TAIL (the
 * current user message), so the cached system prompt is never disturbed. Each
 * stored turn keeps the stamp it was asked under, which is exactly what lets
 * the model tell an old «اليوم» in history from the current one. It is the
 * OUTERMOST wrapper on both surfaces, so it unwraps first.
 */
class TurnClock
{
    /** First line of every wrapped prompt — the unwrap guard. */
    private const SENTINEL = '[الوقت الحالي عند هذه الرسالة — هذا هو «اليوم» المعتمد؛ أي تاريخ في الرسائل السابقة قديم]';

    /** Marker separating the stamp from the wrapped message. */
    private const MESSAGE_MARKER = 'رسالة المستخدم:';

    public function wrap(string $prompt, ?CarbonImmutable $now = null): string
    {
        return self::SENTINEL."\n".$this->stamp($now ?? CarbonImmutable::now((string) config('app.timezone', 'UTC')))
            ."\n\n".self::MESSAGE_MARKER."\n".$prompt;
    }

    /**
     * Return the wrapped prompt from a stored (possibly stamped) message.
     * Content this class did not produce passes through.
     */
    public function unwrap(string $content): string
    {
        if (! str_starts_with($content, self::SENTINEL)) {
            return $content;
        }

        $marker = self::MESSAGE_MARKER."\n";

        if (! str_contains($content, $marker)) {
            return $content;
        }

        return Str::after($content, $marker);
    }

    /**
     * "الجمعة 4 ديسمبر 2026م — ٢٤ جمادى الآخرة ١٤٤٨ هـ — 11:14 ص بتوقيت السعودية (2026-12-04)".
     */
    public function stamp(CarbonImmutable $now): string
    {
        return sprintf(
            '%sم — %s — الساعة %s بتوقيت %s (%s)',
            $now->locale('ar')->translatedFormat('l j F Y'),
            HijriDate::longArabic($now),
            $now->locale('ar')->translatedFormat('g:i a'),
            $now->getTimezone()->getName() === 'Asia/Riyadh' ? 'السعودية' : $now->getTimezone()->getName(),
            $now->toDateString(),
        );
    }
}
