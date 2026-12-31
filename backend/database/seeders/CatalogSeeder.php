<?php

namespace Database\Seeders;

use App\Models\Chapter;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use Illuminate\Database\Seeder;

/**
 * Idempotent sample catalog: tracks/levels/subjects/chapters, sample
 * questions (Bangla + English, free + subscription) and plans.
 * Safe to re-run; rows are matched by slug / question body.
 */
class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        $chapters = $this->seedCatalog();
        $this->seedQuestions($chapters);
        $this->seedPlans();
    }

    /** @return array<string, Chapter> keyed by "subject-slug/chapter-slug" */
    private function seedCatalog(): array
    {
        // track slug => [name_en, name_bn, levels]
        // level slug => [name_en, name_bn, is_free, subjects]
        // subject slug => [name_en, name_bn, chapters]
        // chapter slug => [name_en, name_bn]
        $catalog = [
            'school' => ['School', 'স্কুল', [
                'class-9-10' => ['Class 9-10 (SSC)', 'নবম-দশম শ্রেণি (এসএসসি)', true, [
                    'mathematics' => ['Mathematics', 'গণিত', [
                        'algebra' => ['Algebra', 'বীজগণিত'],
                        'geometry' => ['Geometry', 'জ্যামিতি'],
                    ]],
                    'english' => ['English', 'ইংরেজি', [
                        'grammar' => ['Grammar', 'ব্যাকরণ'],
                    ]],
                ]],
                'hsc' => ['HSC', 'এইচএসসি', false, [
                    'accounting' => ['Accounting', 'হিসাববিজ্ঞান', [
                        'financial-statements' => ['Financial Statements', 'আর্থিক বিবরণী'],
                    ]],
                ]],
            ]],
            'icab' => ['ICAB', 'আইসিএবি', [
                'certificate-level' => ['Certificate Level', 'সার্টিফিকেট লেভেল', false, [
                    'financial-accounting' => ['Financial Accounting', 'আর্থিক হিসাববিজ্ঞান', [
                        'double-entry' => ['Double Entry', 'দ্বৈত দাখিলা'],
                    ]],
                ]],
            ]],
            'icmab' => ['ICMAB', 'আইসিএমএবি', [
                'operational-level' => ['Operational Level', 'অপারেশনাল লেভেল', false, [
                    'management-accounting' => ['Management Accounting', 'ব্যবস্থাপনা হিসাববিজ্ঞান', [
                        'cost-behaviour' => ['Cost Behaviour', 'ব্যয়ের আচরণ'],
                    ]],
                ]],
            ]],
            'university-admission' => ['University Admission', 'বিশ্ববিদ্যালয় ভর্তি', [
                'science' => ['Science', 'বিজ্ঞান', false, [
                    'general-knowledge' => ['General Knowledge', 'সাধারণ জ্ঞান', [
                        'bangladesh' => ['Bangladesh', 'বাংলাদেশ'],
                    ]],
                ]],
            ]],
        ];

        $chapters = [];
        $trackOrder = 0;
        foreach ($catalog as $trackSlug => [$trackEn, $trackBn, $levels]) {
            $track = Track::query()->firstOrCreate(
                ['slug' => $trackSlug],
                ['name_en' => $trackEn, 'name_bn' => $trackBn,
                 'sort_order' => $trackOrder++, 'is_active' => true]
            );

            $levelOrder = 0;
            foreach ($levels as $levelSlug => [$levelEn, $levelBn, $isFree, $subjects]) {
                $level = Level::query()->firstOrCreate(
                    ['track_id' => $track->id, 'slug' => $levelSlug],
                    ['name_en' => $levelEn, 'name_bn' => $levelBn,
                     'sort_order' => $levelOrder++, 'is_free' => $isFree, 'is_active' => true]
                );

                $subjectOrder = 0;
                foreach ($subjects as $subjectSlug => [$subjectEn, $subjectBn, $chapterRows]) {
                    $subject = Subject::query()->firstOrCreate(
                        ['level_id' => $level->id, 'slug' => $subjectSlug],
                        ['name_en' => $subjectEn, 'name_bn' => $subjectBn,
                         'sort_order' => $subjectOrder++, 'is_active' => true]
                    );

                    $chapterOrder = 0;
                    foreach ($chapterRows as $chapterSlug => [$chapterEn, $chapterBn]) {
                        $chapters["{$subjectSlug}/{$chapterSlug}"] = Chapter::query()->firstOrCreate(
                            ['subject_id' => $subject->id, 'slug' => $chapterSlug],
                            ['name_en' => $chapterEn, 'name_bn' => $chapterBn,
                             'sort_order' => $chapterOrder++, 'is_active' => true]
                        );
                    }
                }
            }
        }

        return $chapters;
    }

    /** @param array<string, Chapter> $chapters */
    private function seedQuestions(array $chapters): void
    {
        // [chapter key, type, access_scope, difficulty, body_en, body_bn,
        //  explanation_en, explanation_bn, options[[en, bn, is_correct]...], numeric_answer]
        $questions = [
            ['mathematics/algebra', 'single_choice', 'free', 'easy',
                'If x + 5 = 12, what is x?', 'x + 5 = 12 হলে x-এর মান কত?',
                'x = 12 - 5 = 7.', 'x = 12 - 5 = 7।',
                [['5', '৫', false], ['7', '৭', true], ['12', '১২', false], ['17', '১৭', false]], null],
            ['mathematics/geometry', 'single_choice', 'free', 'easy',
                'What is the sum of the angles of a triangle?', 'ত্রিভুজের কোণগুলোর সমষ্টি কত?',
                'The angles of any triangle add up to 180 degrees.', 'যেকোনো ত্রিভুজের কোণের সমষ্টি ১৮০ ডিগ্রি।',
                [['90 degrees', '৯০ ডিগ্রি', false], ['180 degrees', '১৮০ ডিগ্রি', true],
                 ['270 degrees', '২৭০ ডিগ্রি', false], ['360 degrees', '৩৬০ ডিগ্রি', false]], null],
            ['mathematics/algebra', 'true_false', 'free', 'easy',
                '0 is an even number.', '০ একটি জোড় সংখ্যা।',
                '0 is divisible by 2 with no remainder, so it is even.', '০-কে ২ দিয়ে ভাগ করলে ভাগশেষ থাকে না, তাই এটি জোড়।',
                [['True', 'সত্য', true], ['False', 'মিথ্যা', false]], null],
            ['mathematics/algebra', 'numeric', 'free', 'medium',
                'What is 15% of 200?', '২০০-এর ১৫% কত?',
                '200 x 15/100 = 30.', '২০০ × ১৫/১০০ = ৩০।',
                [], 30],
            ['english/grammar', 'single_choice', 'free', 'easy',
                'She ___ to school every day.', 'She ___ to school every day. (শূন্যস্থানে কোনটি বসবে?)',
                'Third person singular takes "goes" in the present simple.', 'Third person singular-এর ক্ষেত্রে present simple-এ "goes" হয়।',
                [['go', 'go', false], ['goes', 'goes', true], ['gone', 'gone', false], ['going', 'going', false]], null],
            ['general-knowledge/bangladesh', 'single_choice', 'free', 'easy',
                'What is the capital of Bangladesh?', 'বাংলাদেশের রাজধানী কোনটি?',
                'Dhaka is the capital of Bangladesh.', 'ঢাকা বাংলাদেশের রাজধানী।',
                [['Chattogram', 'চট্টগ্রাম', false], ['Khulna', 'খুলনা', false],
                 ['Dhaka', 'ঢাকা', true], ['Rajshahi', 'রাজশাহী', false]], null],
            ['accounting/financial-statements', 'single_choice', 'subscription', 'medium',
                'Which of the following is an asset?', 'নিচের কোনটি সম্পদ?',
                'Cash is an asset; the others are liabilities, equity or income.',
                'নগদ অর্থ সম্পদ; বাকিগুলো দায়, মালিকানা স্বত্ব বা আয়।',
                [['Cash', 'নগদ অর্থ', true], ['Loan payable', 'ঋণ প্রদেয়', false],
                 ['Capital', 'মূলধন', false], ['Revenue', 'রাজস্ব', false]], null],
            ['accounting/financial-statements', 'multiple_choice', 'subscription', 'medium',
                'Which of the following are current assets?', 'নিচের কোনগুলো চলতি সম্পদ?',
                'Cash and inventory are current assets; land and a long-term loan are not.',
                'নগদ অর্থ ও মজুদ পণ্য চলতি সম্পদ; জমি ও দীর্ঘমেয়াদি ঋণ নয়।',
                [['Cash', 'নগদ অর্থ', true], ['Inventory', 'মজুদ পণ্য', true],
                 ['Land', 'জমি', false], ['Long-term loan', 'দীর্ঘমেয়াদি ঋণ', false]], null],
            ['financial-accounting/double-entry', 'single_choice', 'subscription', 'medium',
                'A debit entry increases which of the following?', 'ডেবিট দাখিলায় কোনটি বৃদ্ধি পায়?',
                'Debits increase assets and expenses.', 'ডেবিটে সম্পদ ও ব্যয় বৃদ্ধি পায়।',
                [['Assets', 'সম্পদ', true], ['Liabilities', 'দায়', false],
                 ['Capital', 'মূলধন', false], ['Income', 'আয়', false]], null],
            ['management-accounting/cost-behaviour', 'single_choice', 'subscription', 'medium',
                'Factory rent is an example of which type of cost?', 'কারখানার ভাড়া কোন ধরনের ব্যয়ের উদাহরণ?',
                'Rent does not change with output level, so it is a fixed cost.',
                'উৎপাদনের পরিমাণের সঙ্গে ভাড়া বদলায় না, তাই এটি স্থায়ী ব্যয়।',
                [['Variable cost', 'পরিবর্তনশীল ব্যয়', false], ['Fixed cost', 'স্থায়ী ব্যয়', true],
                 ['Semi-variable cost', 'আধা-পরিবর্তনশীল ব্যয়', false], ['Step cost', 'ধাপ ব্যয়', false]], null],
        ];

        foreach ($questions as [$chapterKey, $type, $scope, $difficulty, $bodyEn, $bodyBn,
                                 $expEn, $expBn, $options, $numericAnswer]) {
            $chapter = $chapters[$chapterKey];

            $question = Question::query()->firstOrCreate(
                ['subject_id' => $chapter->subject_id, 'body_en' => $bodyEn],
                [
                    'chapter_id' => $chapter->id,
                    'type' => $type,
                    'difficulty' => $difficulty,
                    'access_scope' => $scope,
                    'status' => 'active',
                    'body_bn' => $bodyBn,
                    'explanation_en' => $expEn,
                    'explanation_bn' => $expBn,
                    'marks' => 1,
                    'negative_marks' => $type === 'single_choice' ? 0.25 : 0,
                    'numeric_answer' => $numericAnswer,
                ]
            );

            foreach ($options as $i => [$optEn, $optBn, $isCorrect]) {
                $question->options()->firstOrCreate(
                    ['sort_order' => $i],
                    ['body_en' => $optEn, 'body_bn' => $optBn, 'is_correct' => $isCorrect]
                );
            }
        }
    }

    private function seedPlans(): void
    {
        $plans = [
            // slug, name_en, name_bn, price (BDT), duration_days, sort_order
            ['free', 'Free', 'ফ্রি', 0, 30, 0],
            ['monthly', 'Monthly', 'মাসিক', 199, 30, 1],
            ['yearly', 'Yearly', 'বার্ষিক', 1499, 365, 2],
        ];

        foreach ($plans as [$slug, $nameEn, $nameBn, $price, $days, $order]) {
            SubscriptionPlan::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_en' => $nameEn,
                    'name_bn' => $nameBn,
                    'price' => $price,
                    'duration_days' => $days,
                    'level_id' => null, // covers all levels
                    'scope_type' => 'all',
                    'track_id' => null,
                    'is_active' => true,
                    'sort_order' => $order,
                ]
            );
        }
    }
}
