<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\GatedByAiSettings;
use App\Services\Calculators\GpaCalculator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * UQU 4.0-scale GPA calculation — same math as the site's GPA calculator
 * (حاسبة المعدل). Read-only, pure computation.
 */
class CalculateGpaTool implements Tool
{
    use GatedByAiSettings;

    public function __construct(private readonly GpaCalculator $calculator) {}

    public function description(): Stringable|string
    {
        return 'Calculate a semester or cumulative GPA on the UQU 4.0 scale. '
            .'Pass each course\'s credit hours and letter grade. Grade points: A+ = 4, A = 3.75, B+ = 3.5, B = 3, C+ = 2.5, C = 2, D+ = 1.5, D = 1, F = 0. '
            .'Percentage to letter: 95-100 A+, 90-94 A, 85-89 B+, 80-84 B, 75-79 C+, 70-74 C, 65-69 D+, 60-64 D, below 60 F. '
            .'To get a NEW cumulative GPA, also pass previous_gpa and previous_credits (the student\'s cumulative GPA and hours before these courses). '
            .'To answer "what do I need to reach X", pass previous_gpa, previous_credits, target_gpa and planned_credits (courses may then be empty). '
            .'Rows with zero credits or an unknown grade are ignored, exactly like the site\'s GPA calculator.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($this->aiToolsAreDisabled()) {
            return $this->aiDisabledReply();
        }

        $courses = $request->array('courses');

        $previousGpa = (float) $request->float('previous_gpa');
        $previousCredits = (float) $request->float('previous_credits');

        if ($previousGpa < 0 || $previousGpa > 4 || $previousCredits < 0) {
            return 'المعدل السابق يجب أن يكون بين 0 و4 والساعات السابقة غير سالبة. previous_gpa must be 0–4 and previous_credits >= 0.';
        }

        $targetGpa = (float) $request->float('target_gpa');

        if ($targetGpa > 0) {
            return $this->requiredForTarget($previousGpa, $previousCredits, $targetGpa, (float) $request->float('planned_credits'));
        }

        if ($courses === []) {
            return 'يرجى إدخال قائمة المقررات. Provide at least one course with credits and a grade.';
        }

        $rows = [];

        foreach ($courses as $course) {
            if (! is_array($course)) {
                continue;
            }

            $rows[] = [
                'credits' => $this->scalarToString($course['credits'] ?? ''),
                'grade' => strtoupper($this->scalarToString($course['grade'] ?? '')),
            ];
        }

        $result = $this->calculator->calculate($rows);

        if ($result->totalCredits <= 0) {
            return 'لم يتم احتساب أي مقرر — تأكد من الساعات والتقديرات. No course was counted: every row needs credits > 0 and a valid letter grade (A+, A, B+, B, C+, C, D+, D, F).';
        }

        $lines = [
            "معدل هذه المقررات (GPA of these courses): {$result->gpa} من 4",
            "المعدل التقريبي (approximate): {$result->approximateGpa}",
            "الساعات المحتسبة (credits counted): {$result->totalCredits}",
            "النقاط (grade points): {$result->totalPoints}",
        ];

        if ($previousCredits > 0) {
            $credits = $previousCredits + $result->totalCredits;
            $cumulative = ($previousGpa * $previousCredits + $result->totalPoints) / $credits;

            $lines[] = 'المعدل التراكمي الجديد (new cumulative GPA): '.$this->round($cumulative).' من 4 — على '.$this->round($credits).' ساعة';
        }

        return implode("\n", $lines);
    }

    /**
     * The semester GPA needed over the planned hours to reach a target
     * cumulative GPA, or why it cannot be reached.
     */
    private function requiredForTarget(float $previousGpa, float $previousCredits, float $targetGpa, float $plannedCredits): string
    {
        if ($targetGpa > 4) {
            return 'المعدل المستهدف يجب أن يكون 4 أو أقل. target_gpa must be at most 4.';
        }

        if ($plannedCredits <= 0) {
            return 'أرسل عدد الساعات القادمة (planned_credits) لحساب المعدل المطلوب.';
        }

        $required = ($targetGpa * ($previousCredits + $plannedCredits) - $previousGpa * $previousCredits) / $plannedCredits;

        $lines = [
            "المستهدف (target cumulative): {$targetGpa} بعد {$this->round($plannedCredits)} ساعة قادمة",
            'معدل الفصل/الفصول المطلوب (required GPA over the planned hours): '.$this->round($required),
        ];

        if ($required > 4) {
            $best = ($previousGpa * $previousCredits + 4 * $plannedCredits) / ($previousCredits + $plannedCredits);
            $lines[] = 'غير ممكن خلال هذه الساعات (NOT reachable): أعلى تراكمي ممكن ولو كانت كلها A+ هو '.$this->round($best);
        } elseif ($required <= 0) {
            $lines[] = 'المستهدف متحقق أصلاً بأي درجات ناجحة (already reached).';
        }

        return implode("\n", $lines);
    }

    private function round(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'courses' => $schema->array()
                ->description('The list of courses to include.')
                ->items($schema->object([
                    'credits' => $schema->string()
                        ->description('Credit hours of the course, e.g. "3". Arabic-Indic digits are accepted.')
                        ->required(),
                    'grade' => $schema->string()
                        ->description('The letter grade.')
                        ->enum(['A+', 'A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'F'])
                        ->required(),
                ])),
            'previous_gpa' => $schema->number()
                ->description('Cumulative GPA (0–4) before these courses, to compute the new cumulative GPA or a target.'),
            'previous_credits' => $schema->number()
                ->description('Credit hours already counted in previous_gpa.'),
            'target_gpa' => $schema->number()
                ->description('Target cumulative GPA (0–4) for "what do I need" questions. Requires planned_credits.'),
            'planned_credits' => $schema->number()
                ->description('Credit hours still to be taken toward target_gpa.'),
        ];
    }

    private function scalarToString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
