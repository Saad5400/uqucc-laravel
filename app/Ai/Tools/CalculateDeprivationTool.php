<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\GatedByAiSettings;
use App\Services\Calculators\DeprivationCalculator;
use App\Services\Calculators\DeprivationResult;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Deprivation (حرمان) calculation — the site calculator's rules (deprived
 * only when unexcused absence EXCEEDS 15%, or total absence exceeds 25%),
 * from one of two bases:
 *
 *  - PORTAL (preferred whenever the student has it): the absence percentage
 *    the university portal shows for one section, plus the absence hours
 *    behind it. The portal tracks each section (theory, lab, activity) on its
 *    own base, which is often far smaller than "weekly hours × 17" — students
 *    whose portal read 11% were told 2.94% and that they were safe. The base
 *    is derived from the portal's own numbers, so no week count is assumed.
 *  - WEEKLY: weekly contact hours × weeks (17 unless the student knows
 *    otherwise), clearly reported as an estimate.
 *
 * Read-only, pure computation.
 */
class CalculateDeprivationTool implements Tool
{
    use GatedByAiSettings;

    public function __construct(private readonly DeprivationCalculator $calculator) {}

    public function description(): Stringable|string
    {
        return 'Calculate absence/deprivation status for ONE section of a UQU course (theory, lab and activity are '
            .'tracked separately by the university portal). A student is deprived only when unexcused absence EXCEEDS 15% '
            .'or total absence exceeds 25% of that section\'s hours. '
            .'PREFERRED mode: if the student knows the percentage the portal shows, pass portal_percentage and the absence '
            .'hours behind it (portal_absence_hours) — the real base is derived from them. '
            .'Otherwise pass lectures_per_week (weekly contact hours of that section) and optionally weeks (default 17); '
            .'that result is an ESTIMATE and must be presented as one.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($this->aiToolsAreDisabled()) {
            return $this->aiDisabledReply();
        }

        $unexcused = $request->integer('unexcused_hours');
        $excused = $request->integer('excused_hours');

        if ($unexcused < 0 || $excused < 0) {
            return 'ساعات الغياب لا يمكن أن تكون سالبة. Absence hours cannot be negative.';
        }

        $portalPercentage = (float) $request->float('portal_percentage');

        if ($portalPercentage > 0) {
            return $this->fromPortal($portalPercentage, $request->integer('portal_absence_hours'), $excused);
        }

        $lecturesPerWeek = $request->integer('lectures_per_week');

        if ($lecturesPerWeek < 1) {
            return 'يرجى إدخال نسبة الغياب من البوابة مع ساعاتها، أو عدد ساعات المقرر (للشعبة) في الأسبوع (1 على الأقل). '
                .'Pass portal_percentage + portal_absence_hours, or lectures_per_week >= 1.';
        }

        $weeks = $request->integer('weeks') ?: DeprivationCalculator::WEEKS;

        if ($weeks < 1 || $weeks > 30) {
            return 'عدد الأسابيع غير منطقي. weeks must be between 1 and 30.';
        }

        $result = $this->calculator->forTotalHours($lecturesPerWeek * $weeks, $unexcused, $excused);

        return implode("\n", [
            "طريقة الحساب (basis): تقدير — {$lecturesPerWeek} ساعات أسبوعياً × {$weeks} أسبوعاً (ESTIMATE; the portal's own percentage is authoritative and may use a different base)",
            ...$this->lines($result),
            'تنبيه للعرض (presentation note): قدّم هذه النتيجة كتقدير، واطلب من الطالب مقارنتها بالنسبة الظاهرة في البوابة لهذه الشعبة. لا تقل «اطمئن تماماً».',
        ]);
    }

    private function fromPortal(float $portalPercentage, int $portalAbsenceHours, int $excused): string
    {
        if ($portalAbsenceHours < 1) {
            return 'مع نسبة البوابة أرسل عدد ساعات الغياب التي تمثلها هذه النسبة (1 على الأقل). portal_absence_hours must be >= 1.';
        }

        if ($portalPercentage >= 100) {
            return 'نسبة البوابة يجب أن تكون أقل من 100. portal_percentage must be below 100.';
        }

        $totalHours = (int) round($portalAbsenceHours * 100 / $portalPercentage);

        $result = $this->calculator->forTotalHours($totalHours, max(0, $portalAbsenceHours - $excused), $excused);

        return implode("\n", [
            "طريقة الحساب (basis): من نسبة البوابة — {$portalAbsenceHours} ساعة = {$portalPercentage}% ⇒ إجمالي ساعات الشعبة ≈ {$totalHours} (derived from the portal)",
            ...$this->lines($result),
            'تنبيه للعرض (presentation note): الحساب لهذه الشعبة فقط (نظري أو عملي أو نشاط كلٌّ على حدة). الحرمان عند تجاوز 15% بدون عذر — لا عند بلوغها.',
        ]);
    }

    /**
     * @return list<string>
     */
    private function lines(DeprivationResult $result): array
    {
        $status = $result->isDeprived
            ? 'محروم — تم تجاوز حد الغياب (DEPRIVED: an absence cap is exceeded)'
            : 'غير محروم حتى الآن (not deprived yet)';

        return [
            "الحالة (status): {$status}",
            "إجمالي ساعات الشعبة في الفصل (total term hours): {$result->totalHours}",
            "وزن الساعة الواحدة (weight of one hour): {$result->lectureWeight}%",
            "نسبة الغياب الحالية (current absence rate): {$result->currentAbsenceRate}%",
            "الساعات المتبقية للغياب بدون عذر قبل تجاوز 15% (unexcused hours left): {$result->unexcusedLeft}",
            "الساعات المتبقية للغياب الكلي قبل تجاوز 25% (total absence hours left): {$result->absenceLeft}",
        ];
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'portal_percentage' => $schema->number()
                ->description('The absence percentage the university portal shows for THIS section, e.g. 11. Preferred when known.'),
            'portal_absence_hours' => $schema->integer()
                ->description('How many absence hours that portal percentage represents. Required with portal_percentage.'),
            'lectures_per_week' => $schema->integer()
                ->description('Weekly contact hours of THIS section (not the whole course), at least 1. Used when the portal percentage is unknown.'),
            'weeks' => $schema->integer()
                ->description('Weeks in the term, only if the student states it. Defaults to 17.'),
            'unexcused_hours' => $schema->integer()
                ->description('Weekly mode: absence hours WITHOUT an accepted excuse so far. Defaults to 0.'),
            'excused_hours' => $schema->integer()
                ->description('Absence hours WITH an accepted excuse so far. Defaults to 0.'),
        ];
    }
}
