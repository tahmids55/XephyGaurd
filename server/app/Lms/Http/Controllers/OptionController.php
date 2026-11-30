<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Staff exam builder: MCQ options. A question has at most one correct option. */
class OptionController extends Controller
{
    public function store(Request $request, Question $question)
    {
        abort_unless($question->type === 'mcq', 404);
        $question->exam->ensureEditable();
        $option = $question->options()->create($this->attributes($request));
        $this->keepOneCorrect($option);
        Audit::log('lms.option.create', $option, ['question_id' => $question->id, 'is_correct' => $option->is_correct]);

        return $this->backTo($question, 'Option added.');
    }

    public function update(Request $request, Option $option)
    {
        $option->question->exam->ensureEditable();
        $option->update($this->attributes($request));
        $this->keepOneCorrect($option);
        Audit::log('lms.option.update', $option, ['question_id' => $option->question_id, 'is_correct' => $option->is_correct]);

        return $this->backTo($option->question, 'Option saved.');
    }

    public function destroy(Option $option)
    {
        $option->question->exam->ensureEditable();
        Audit::log('lms.option.delete', $option, ['question_id' => $option->question_id]);
        $option->delete();

        return $this->backTo($option->question, 'Option deleted.');
    }

    /** @return array{body: string, is_correct: bool} */
    private function attributes(Request $request): array
    {
        $data = $request->validate(['body' => 'required|string|max:2000', 'is_correct' => 'sometimes|boolean']);

        return ['body' => $data['body'], 'is_correct' => $request->boolean('is_correct')];
    }

    private function keepOneCorrect(Option $option): void
    {
        if ($option->is_correct) {
            Option::query()->where('question_id', $option->question_id)->whereKeyNot($option->id)
                ->where('is_correct', true)->update(['is_correct' => false]);
        }
    }

    private function backTo(Question $question, string $status): RedirectResponse
    {
        return redirect()->to(route('lms.exams.show', $question->exam_id).'#q'.$question->id)->with('status', $status);
    }
}
