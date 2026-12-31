<?php

namespace Database\Factories;

use App\Models\Project;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Models\TranslationQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationQuestion>
 */
class TranslationQuestionFactory extends Factory
{
    /**
     * @var class-string<TranslationQuestion>
     */
    protected $model = TranslationQuestion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'term' => 'Charge',
            'question' => 'What does “charge” mean here?',
            'suggested_answers' => ['A payment', 'Charging a battery'],
            'status' => TranslationQuestionStatus::Open,
            'grouped_at' => now(),
        ];
    }

    public function ungrouped(): static
    {
        return $this->state(['grouped_at' => null]);
    }

    public function answered(string $answer = 'Charging a battery'): static
    {
        return $this->state([
            'status' => TranslationQuestionStatus::Answered,
            'answer' => $answer,
            'answered_via' => 'web',
            'answered_at' => now(),
        ]);
    }

    public function dismissed(): static
    {
        return $this->state(['status' => TranslationQuestionStatus::Dismissed]);
    }
}
