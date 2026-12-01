<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Question;
use App\Lms\Services\EditorReplay;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Staff exam builder: the stdin / expected stdout pairs of a code question. */
class TestCaseController extends Controller
{
    public function store(Request $request, Question $question)
    {
        abort_unless($question->type === 'code', 404);
        $question->exam->ensureEditable();
        $case = $question->testCases()->create($this->attributes($request));
        Audit::log('lms.test_case.create', $case, ['question_id' => $question->id]);

        return $this->backTo($question, 'Test case added.');
    }

    public function update(Request $request, CodeTestCase $testCase)
    {
        $testCase->question->exam->ensureEditable();
        $testCase->update($this->attributes($request));
        Audit::log('lms.test_case.update', $testCase, ['question_id' => $testCase->question_id]);

        return $this->backTo($testCase->question, 'Test case saved.');
    }

    public function destroy(CodeTestCase $testCase)
    {
        $testCase->question->exam->ensureEditable();
        Audit::log('lms.test_case.delete', $testCase, ['question_id' => $testCase->question_id]);
        $testCase->delete();

        return $this->backTo($testCase->question, 'Test case deleted.');
    }

    /** @return array{stdin: string, expected_stdout: string, points: float, hidden: bool} */
    private function attributes(Request $request): array
    {
        $data = $request->validate([
            'stdin' => 'nullable|string|max:16000',
            'expected_stdout' => 'present|nullable|string|max:65535',
            'points' => 'required|numeric|decimal:0,2|min:0|max:999',
            'hidden' => 'sometimes|boolean',
        ]);
        // Browsers submit textareas with CRLF; programs print LF. An empty expected output is allowed.
        $text = fn (?string $value) => EditorReplay::normalize((string) $value);

        return [
            'stdin' => $text($data['stdin'] ?? null),
            'expected_stdout' => $text($data['expected_stdout']),
            'points' => (float) $data['points'],
            'hidden' => $request->boolean('hidden'),
        ];
    }

    private function backTo(Question $question, string $status): RedirectResponse
    {
        return redirect()->to(route('lms.exams.show', $question->exam_id).'#q'.$question->id)->with('status', $status);
    }
}
