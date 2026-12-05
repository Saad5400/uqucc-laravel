<?php

use App\Ai\Chat\NarrationFilter;
use Laravel\Ai\Responses\Data\ToolCall as ToolCallData;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;

function delta(string $text): TextDelta
{
    return new TextDelta('e'.uniqid(), 'm1', $text, time());
}

function toolCall(string $name = 'search_content'): ToolCall
{
    return new ToolCall('e'.uniqid(), new ToolCallData('c'.uniqid(), $name, []), time());
}

/**
 * @param  iterable<mixed>  $events
 */
function streamedText(iterable $events): string
{
    $text = '';

    foreach ((new NarrationFilter)->stream($events) as $event) {
        if ($event instanceof TextDelta) {
            $text .= $event->delta;
        }
    }

    return $text;
}

it('drops narration written before each tool call from the live stream', function () {
    $events = [
        delta('دعني أبحث في الدليل… '),
        toolCall(),
        delta('خليني أقرأ الصفحة.'),
        toolCall('get_page'),
        delta('شروط الحرمان: تجاوز 15% غياباً بدون عذر.'),
    ];

    expect(streamedText($events))->toBe('شروط الحرمان: تجاوز 15% غياباً بدون عذر.');
});

it('releases a long run as the answer without waiting for the end of the stream', function () {
    $long = str_repeat('جواب طويل ', 40);

    $released = [];

    foreach ((new NarrationFilter)->stream([delta($long), delta(' تكملة')]) as $event) {
        $released[] = $event->delta;
    }

    expect(implode('', $released))->toBe($long.' تكملة');
});

it('passes a tool-free answer through untouched', function () {
    expect(streamedText([delta('مرحبا '), delta('بك')]))->toBe('مرحبا بك');
});
