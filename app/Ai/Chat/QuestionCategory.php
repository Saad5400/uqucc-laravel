<?php

namespace App\Ai\Chat;

/**
 * A topic the assistant needs more than the core prompt to answer well.
 *
 * Each case owns everything that makes its turns different: the words that
 * identify it ({@see QuestionClassifier}) and the guidance the model gets for
 * it ({@see CategoryContext} injects that guidance, plus pre-fetched evidence,
 * into the turn tail). Adding a topic means adding a case here — the core
 * prompt stays short, and guidance that only matters sometimes is only paid
 * for when it matters.
 *
 * Guidance here is HOW to answer well. Rules the assistant must never break
 * stay in the agent's own instructions unconditionally: a classifier miss must
 * never be able to switch a safety rule off.
 */
enum QuestionCategory: string
{
    case Tutors = 'tutors';

    case Absence = 'absence';

    case Majors = 'majors';

    case Gpa = 'gpa';

    /**
     * Words that put a question in this category, matched against the
     * Arabic-normalized message. Latin words match whole-word only. Cases are
     * tried in declaration order, so the narrower topics come first.
     *
     * @return list<string>
     */
    public function keywords(): array
    {
        return match ($this) {
            self::Tutors => [
                'خصوصي',
                'خصوصيين',
                'خصوصين',
                'مدرس خاص',
                'معلم خاص',
                'tutor',
                'tutors',
            ],
            self::Absence => [
                'غياب',
                'غيابي',
                'غبت',
                'اغيب',
                'أغيب',
                'تغيب',
                'حرمان',
                'محروم',
                'انحرم',
                'absence',
                'absences',
            ],
            self::Gpa => [
                'معدل',
                'معدلي',
                'تراكمي',
                'gpa',
            ],
            self::Majors => [
                'تخصص',
                'التخصصات',
                'مسار',
                'علوم الحاسب',
                'هندسة الحاسب',
                'هندسة البرمجيات',
                'الذكاء الاصطناعي',
                'الأمن السيبراني',
                'سيبراني',
                'علم البيانات',
                'تفاعل الإنسان',
                'major',
                'majors',
                'specialization',
            ],
        };
    }

    /**
     * Words that veto the category even when a keyword matched. Only Majors
     * needs them: a major's name inside «مقدمة في الذكاء الاصطناعي» names a
     * COURSE, and «لابتوب يناسب تخصصي» is a shopping question — both used to
     * pull in the whole majors source pack and answer the wrong question.
     *
     * @return list<string>
     */
    public function excludes(): array
    {
        return match ($this) {
            self::Majors => [
                'لابتوب',
                'لاب توب',
                'laptop',
                'جهاز',
                'مقدمة في',
                'مادة',
                'ماده',
                'مقرر',
                'كورس',
                'شابتر',
                'محاضرة',
            ],
            default => [],
        };
    }

    /**
     * Whether the turn also gets the index of every readable document. Only
     * majors answers are built from whole documents (one per major); the
     * others are answered from the retrieved snippets plus a tool.
     */
    public function wantsDocumentIndex(): bool
    {
        return $this === self::Majors;
    }

    /**
     * One line framing the injected evidence for this category.
     */
    public function intro(): string
    {
        return match ($this) {
            self::Tutors => 'سؤال المستخدم عن المدرسين الخصوصيين («خصوصي/خصوصيين» هنا تعني مدرساً خصوصياً، لا الخصوصية ولا الجامعات الخاصة). جُهّزت لك أدناه مصادر الدليل ذات الصلة.',
            self::Absence => 'سؤال المستخدم عن الغياب أو الحرمان. جُهّزت لك أدناه مصادر الدليل ذات الصلة مسبقاً — اعتمد عليها بدل التخمين.',
            self::Gpa => 'سؤال المستخدم عن المعدل. جُهّزت لك أدناه مصادر الدليل ذات الصلة مسبقاً — اعتمد عليها بدل التخمين.',
            self::Majors => 'سؤال المستخدم يخص تخصصات الكلية. جُهّزت لك أدناه مصادر الدليل ذات الصلة مسبقاً — اعتمد عليها بدل التخمين.',
        };
    }

    /**
     * How to answer well in this category, appended after the evidence.
     */
    public function directives(): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        return match ($this) {
            self::Tutors => <<<TEXT
            إرشادات هذا النوع من الأسئلة:
            - الدليل يجمع المدرسين الخصوصيين في صفحة واحدة: [الخصوصيين]({$baseUrl}/adwat/alkhosousieen). وجّه الطالب إليها مباشرة ليختار المدرس حسب المادة ويتواصل معه.
            - لا تذكر أسماء مدرسين ولا أرقامهم ولا أسعارهم ولا تُرشّح أحداً بعينه، ولا تقل «الدليل ما يذكر أحداً» — القائمة موجودة في الصفحة نفسها.
            - إن اشتكى الطالب من مدرس (لم يحضر، أخذ المبلغ واختفى…) فتعاطف معه باختصار، وانصحه بالاحتفاظ بإثبات التحويل والمحادثات، وأن يبلّغ فريق الدليل عبر وسيلة التواصل المذكورة في الصفحة.
            TEXT,
            self::Absence => <<<TEXT
            إرشادات هذا النوع من الأسئلة:
            - البوابة الجامعية تحسب الغياب لكل شعبة على حدة (النظري، والعملي، والنشاط)، وكثيراً ما يكون أساسها أصغر من «ساعات الأسبوع × 17». فإذا ذكر الطالب النسبة الظاهرة له في البوابة فهي المرجع: مرّرها إلى calculate_deprivation مع عدد الساعات التي تمثلها (portal_percentage وportal_absence_hours)، ولا تعارضها بحسابك.
            - إن لم يذكر نسبة البوابة فاسأله عنها أولاً (ولأي شعبة: نظري أم عملي). وإن لم تتوفر فاحسب بـ lectures_per_week لساعات تلك الشعبة وحدها، وقل صراحةً إنه تقدير على افتراض 17 أسبوعاً وقد يختلف عن البوابة.
            - الحرمان عند «تجاوز» 15% غياباً بدون عذر (أو تجاوز 25% إجمالاً) — بلوغ 15% بالضبط ليس حرماناً.
            - لا تقل «اطمئن تماماً» ولا «مستحيل تنحرم»: اذكر الهامش المتبقي بالساعات، ونبّه أن غياب محاضرة واحدة قد يساوي أكثر من ساعة.
            - للحساب بنفسه: [حاسبة الحرمان]({$baseUrl}/adwat/hasbh-alhrman)، وللائحة: [الغياب والحرمان]({$baseUrl}/algamaa-oalagraaaat-alakadymy/alloayh/alghyab-oalhrman).
            TEXT,
            self::Gpa => <<<TEXT
            إرشادات هذا النوع من الأسئلة:
            - أي رقم معدل يُحسب بأداة calculate_gpa لا يدوياً. للمعدل التراكمي الجديد مرّر previous_gpa وprevious_credits مع مقررات الفصل، ولسؤال «كم أحتاج عشان أوصل X» مرّر target_gpa وplanned_credits.
            - إن أعطاك الطالب درجات بالنسب المئوية فحوّلها لتقديرات بالجدول الوارد في وصف الأداة قبل الحساب (مثلاً 88 = B+ وليست A).
            - إن نقصتك ساعات مقرر أو تقديره فاسأل عنها بدل افتراضها.
            - للحساب بنفسه: [حاسبة المعدل]({$baseUrl}/adwat/hasbh-almadl).
            TEXT,
            self::Majors => <<<'TEXT'
            إرشادات هذا النوع من الأسئلة:
            - لا تذكر اسم تخصص ولا تصف موادّه ولا طبيعته ولا مجالات عمله ما لم يرد في المصادر أعلاه أو في مستند تقرؤه الآن بأداة get_document. معرفتك العامة عن هذه الكلية ناقصة وفيها أسماء تخصصات لا وجود لها فيها.
            - المقتطفات أعلاه مختصرة: إن احتجت تفصيلاً أوفى عن تخصص فاقرأ مستنده كاملاً بأداة get_document برقمه من الفهرس، ولا تُكمل النقص من عندك.
            - اعرض لكل تخصص تذكره: ما يُدرَس فيه، وما يميّزه، وما قد يصعُب فيه أو لا يناسب كل أحد، ونوع العمل الذي يقود إليه — كما ورد في المصدر ومنسوباً إليه.
            - مستندات «تعريف عن تخصص …» مساهمات طلابية غير رسمية، وليست إحصاءات سوق ولا قراراً من الكلية؛ نبّه على ذلك عند الاعتماد عليها.
            - أعِد القرار للطالب: أيّها أقرب لما يستمتع به فعلاً، واقترح عليه سؤال طلاب التخصص نفسه أو الكلية.
            TEXT,
        };
    }
}
