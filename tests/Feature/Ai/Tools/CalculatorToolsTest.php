<?php

use App\Ai\Tools\CalculateDeprivationTool;
use App\Ai\Tools\CalculateGpaTool;
use App\Ai\Tools\CalculateTransferTool;
use App\Settings\AiSettings;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $settings = app(AiSettings::class);
    $settings->ai_enabled = true;
    $settings->save();
});

it('calculates a gpa from a course list', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'courses' => [
            ['credits' => '3', 'grade' => 'A+'],
            ['credits' => '3', 'grade' => 'B'],
        ],
    ]));

    expect($reply)->toContain('3.5')
        ->toContain('6')
        ->toContain('21');
});

it('accepts numeric credits and lowercase grades', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'courses' => [
            ['credits' => 3, 'grade' => 'a+'],
        ],
    ]));

    expect($reply)->toContain('4');
});

it('asks for courses when the gpa list is empty', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request(['courses' => []]));

    expect($reply)->toContain('يرجى إدخال قائمة المقررات');
});

it('reports when no gpa row could be counted', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'courses' => [
            ['credits' => '0', 'grade' => 'A+'],
            ['credits' => '3', 'grade' => 'Z'],
        ],
    ]));

    expect($reply)->toContain('لم يتم احتساب أي مقرر');
});

it('calculates deprivation limits', function () {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request([
        'lectures_per_week' => 2,
        'unexcused_hours' => 4,
        'excused_hours' => 4,
    ]));

    expect($reply)->toContain('غير محروم')
        ->toContain('34')
        ->toContain('23.53');
});

it('flags a deprived student', function () {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request([
        'lectures_per_week' => 2,
        'unexcused_hours' => 6,
    ]));

    expect($reply)->toContain('محروم')
        ->toContain('DEPRIVED');
});

it('rejects invalid deprivation input', function (array $arguments, string $message) {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request($arguments));

    expect($reply)->toContain($message);
})->with([
    'missing lectures_per_week' => [[], 'ساعات المقرر'],
    'zero lectures_per_week' => [['lectures_per_week' => 0], 'ساعات المقرر'],
    'negative absence hours' => [['lectures_per_week' => 2, 'unexcused_hours' => -1], 'سالبة'],
]);

it('calculates the transfer composite score', function () {
    $reply = (string) app(CalculateTransferTool::class)->handle(new Request([
        'weighted_score' => 80,
        'cumulative_gpa' => 4,
    ]));

    expect($reply)->toContain('90');
});

it('supports a custom transfer percentage split', function () {
    $reply = (string) app(CalculateTransferTool::class)->handle(new Request([
        'weighted_score' => 80,
        'cumulative_gpa' => 4,
        'weighted_percentage' => 70,
        'gpa_percentage' => 30,
    ]));

    expect($reply)->toContain('86');
});

it('rejects non-positive transfer inputs', function () {
    $reply = (string) app(CalculateTransferTool::class)->handle(new Request([
        'weighted_score' => 0,
        'cumulative_gpa' => 4,
    ]));

    expect($reply)->toContain('أكبر من صفر');
});

it('returns a disabled message from every calculator when the master ai kill switch is off', function () {
    $settings = app(AiSettings::class);
    $settings->ai_enabled = false;
    $settings->save();

    $gpa = (string) app(CalculateGpaTool::class)->handle(new Request([
        'courses' => [['credits' => '3', 'grade' => 'A+']],
    ]));
    $deprivation = (string) app(CalculateDeprivationTool::class)->handle(new Request(['lectures_per_week' => 2]));
    $transfer = (string) app(CalculateTransferTool::class)->handle(new Request([
        'weighted_score' => 80,
        'cumulative_gpa' => 4,
    ]));

    expect($gpa)->toContain('معطلة')
        ->and($deprivation)->toContain('معطلة')
        ->and($transfer)->toContain('معطلة');
});

it('derives the real base from the portal percentage instead of assuming 17 weeks', function () {
    // The portal showed 11% after 4 theory hours: the base is ~36 hours, not 68.
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request([
        'portal_percentage' => 11,
        'portal_absence_hours' => 4,
    ]));

    expect($reply)->toContain('من نسبة البوابة')
        ->toContain('≈ 36')
        ->toContain('(unexcused hours left): 1')
        ->toContain('غير محروم');
});

it('treats exactly 15 percent as not yet deprived', function () {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request([
        'portal_percentage' => 15,
        'portal_absence_hours' => 3,
    ]));

    expect($reply)->toContain('غير محروم')
        ->toContain('(unexcused hours left): 0');
});

it('labels the weekly calculation as an estimate and honours a stated week count', function () {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request([
        'lectures_per_week' => 2,
        'weeks' => 15,
        'unexcused_hours' => 2,
    ]));

    expect($reply)->toContain('تقدير')
        ->toContain('(total term hours): 30')
        ->toContain('لا تقل «اطمئن تماماً»');
});

it('rejects a portal percentage without the hours behind it', function () {
    $reply = (string) app(CalculateDeprivationTool::class)->handle(new Request(['portal_percentage' => 5]));

    expect($reply)->toContain('portal_absence_hours');
});

it('folds a semester into a previous cumulative gpa', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'previous_gpa' => 3.5,
        'previous_credits' => 30,
        'courses' => [['credits' => '15', 'grade' => 'A+']],
    ]));

    expect($reply)->toContain('المعدل التراكمي الجديد (new cumulative GPA): 3.67')
        ->toContain('على 45.00 ساعة');
});

it('answers what semester gpa a target needs', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'previous_gpa' => 3.5,
        'previous_credits' => 60,
        'target_gpa' => 3.6,
        'planned_credits' => 15,
    ]));

    expect($reply)->toContain('(required GPA over the planned hours): 4.00');
});

it('says when a target cannot be reached in the planned hours', function () {
    $reply = (string) app(CalculateGpaTool::class)->handle(new Request([
        'previous_gpa' => 3.0,
        'previous_credits' => 90,
        'target_gpa' => 3.75,
        'planned_credits' => 15,
    ]));

    expect($reply)->toContain('NOT reachable')
        ->toContain('3.14');
});
