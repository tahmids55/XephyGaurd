<?php

declare(strict_types=1);

namespace App\Lms\Services;

use App\Lms\Models\Attempt;
use App\Lms\Models\Question;
use Illuminate\Database\Eloquent\Collection;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The questions and options of one attempt, in that student's order. The order is not stored: it is
 * seeded with the attempt id, so every page load repeats it (exam content is frozen once an attempt exists).
 */
final class ExamPaper
{
    /** @return Collection<int, Question> each with its `options` relation in the same attempt's order */
    public static function for(Attempt $attempt): Collection
    {
        // only questions of the exam's type: an MCQ paper shows no editor, a code playground no options
        $questions = $attempt->exam->questions()->where('type', $attempt->exam->type)->with(['options' => fn ($q) => $q->orderBy('id')])->get();
        if (! $attempt->exam->shuffle) {
            return $questions;
        }
        $random = new Randomizer(new Mt19937($attempt->id));
        foreach ($questions as $question) {
            $question->setRelation('options', new Collection($random->shuffleArray($question->options->all())));
        }

        return new Collection($random->shuffleArray($questions->all()));
    }
}
