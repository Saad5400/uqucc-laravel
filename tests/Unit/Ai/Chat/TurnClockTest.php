<?php

use App\Ai\Chat\TurnClock;
use Carbon\CarbonImmutable;

it('stamps the turn with the gregorian and hijri date in saudi time', function () {
    $now = CarbonImmutable::parse('2026-12-04 11:14', 'Asia/Riyadh');

    $wrapped = (new TurnClock)->wrap('كم باقي على الإجازة؟', $now);

    expect($wrapped)
        ->toStartWith('[الوقت الحالي')
        ->toContain('الجمعة 4 ديسمبر 2026م')
        ->toContain('١٤٤٨')
        ->toContain('بتوقيت السعودية')
        ->toContain('(2026-12-04)')
        ->toEndWith("رسالة المستخدم:\nكم باقي على الإجازة؟");
});

it('unwraps back to exactly what it wrapped', function () {
    $clock = new TurnClock;

    $wrapped = $clock->wrap("سطر\nثاني", CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Riyadh'));

    expect($clock->unwrap($wrapped))->toBe("سطر\nثاني");
});

it('leaves content it did not produce alone', function () {
    expect((new TurnClock)->unwrap('رسالة المستخدم:\nعادية'))->toBe('رسالة المستخدم:\nعادية');
});
