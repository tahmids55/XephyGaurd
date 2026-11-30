<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff exam builder: questions. A question has its exam's type (code playground or multiple choice). A new
 * question may bring its MCQ options or code test cases along, so the builder's "Save all" adds it in one step.
 */
class QuestionController extends Controller
{
    public function store(Request $request, Exam $exam)
    {
        $exam->ensureEditable();
        $type = $exam->type;
        $attributes = $this->attributes($request, $type);
        $attributes['position'] ??= min(65535, (int) $exam->questions()->max('position') + 1);
        $children = $type === 'mcq' ? $this->options($request) : $this->testCases($request);
        $question = DB::transaction(function () use ($exam, $type, $attributes, $children) {
            $question = $exam->questions()->create($attributes + ['type' => $type]);
            Audit::log('lms.question.create', $question, ['exam_id' => $exam->id, 'type' => $type]);
            foreach ($children as $child) {
                if ($type === 'mcq') {
                    $option = $question->options()->create($child);
                    Audit::log('lms.option.create', $option, ['question_id' => $question->id, 'is_correct' => $option->is_correct]);
                } else {
                    $case = $question->testCases()->create($child);
                    Audit::log('lms.test_case.create', $case, ['question_id' => $question->id]);
                }
            }

            return $question;
        });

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

    /**
     * Options sent with a new MCQ question; at most one is correct.
     *
     * @return list<array{body: string, is_correct: bool}>
     */
    private function options(Request $request): array
    {
        $data = $request->validate([
            'options' => 'nullable|array|max:20',
            'options.*.body' => 'required|string|max:2000',
            'options.*.is_correct' => 'sometimes|boolean',
        ]);
        $options = array_map(fn (array $o) => ['body' => $o['body'], 'is_correct' => (bool) ($o['is_correct'] ?? false)],
            array_values($data['options'] ?? []));
        if (count(array_filter(array_column($options, 'is_correct'))) > 1) {
            throw ValidationException::withMessages(['options' => 'Mark only one option as correct.']);
        }

        return $options;
    }

    /**
     * Test cases sent with a new code question, normalized as TestCaseController does.
     *
     * @return list<array{stdin: string, expected_stdout: string, points: float, hidden: bool}>
     */
    private function testCases(Request $request): array
    {
        $data = $request->validate([
            'test_cases' => 'nullable|array|max:50',
            'test_cases.*.stdin' => 'nullable|string|max:16000',
            'test_cases.*.expected_stdout' => 'nullable|string|max:65535',
            'test_cases.*.points' => 'required|numeric|decimal:0,2|min:0|max:999',
            'test_cases.*.hidden' => 'sometimes|boolean',
        ]);
        $text = fn (?string $value) => str_replace("\r\n", "\n", (string) $value);

        return array_map(fn (array $c) => [
            'stdin' => $text($c['stdin'] ?? null),
            'expected_stdout' => $text($c['expected_stdout'] ?? null),
            'points' => (float) $c['points'],
            'hidden' => (bool) ($c['hidden'] ?? false),
        ], array_values($data['test_cases'] ?? []));
    }

    private function backTo(Question $question, string $status): RedirectResponse|JsonResponse
    {
        if (request()->expectsJson()) {
            return response()->json(['id' => $question->id, 'message' => $status]);
        }

        return redirect()->to(route('lms.exams.show', $question->exam_id).'#q'.$question->id)->with('status', $status);
    }
}
