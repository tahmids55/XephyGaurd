<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff exam builder: questions. The type is chosen when a question is added and does not change. */
class QuestionController extends Controller
{
    public function store(Request $request, Exam $exam)
    {
        $exam->ensureEditable();
        $type = $request->validate(['type' => ['required', Rule::in(Question::TYPES)]])['type'];
        $attributes = $this->attributes($request, $type);
        $attributes['position'] ??= min(65535, (int) $exam->questions()->max('position') + 1);
        $question = $exam->questions()->create($attributes + ['type' => $type]);
        Audit::log('lms.question.create', $question, ['exam_id' => $exam->id, 'type' => $type]);

        return $this->backTo($question, 'Question added.');
    }

    public function update(Request $request, Question $question)
    {
        $question->exam->ensureEditable();
        $attributes = $this->attributes($request, $question->type);
        $attributes['position'] ??= $question->position;
        $question->update($attributes);
        Audit::log('lms.question.update', $question, ['exam_id' => $question->exam_id]);

        return $this->backTo($question, 'Question saved.');
    }

    public function destroy(Question $question)
    {
        $question->exam->ensureEditable();
        Audit::log('lms.question.delete', $question, ['exam_id' => $question->exam_id]);
        $question->delete();

        return redirect()->route('lms.exams.show', $question->exam_id)->with('status', 'Question deleted.');
    }

    /** @return array<string, mixed> */
    private function attributes(Request $request, string $type): array
    {
        $rules = [
            'body' => 'required|string|max:10000',
            'points' => 'required|numeric|decimal:0,2|min:0|max:999',
            'position' => 'nullable|integer|min:0|max:65535',
        ];
        if ($type === 'code') {
            $rules['language'] = ['required', Rule::in(Question::LANGUAGES)];
            $rules['starter_code'] = 'nullable|string|max:16000';
        }
        $data = $request->validate($rules) + ['position' => null];
        if ($type === 'code') {
            $data['starter_code'] = str_replace("\r\n", "\n", (string) ($data['starter_code'] ?? ''));
        }

        return $data;
    }

    private function backTo(Question $question, string $status): RedirectResponse
    {
        return redirect()->to(route('lms.exams.show', $question->exam_id).'#q'.$question->id)->with('status', $status);
    }
}
