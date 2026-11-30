<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** LMS builder "Save all": a new question arrives with its test cases (code) or options (MCQ) in one request. */
class LmsQuestionWithChildrenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::create(['name' => 'Teacher', 'email' => 'ta@lab.test', 'password' => 'correct-horse-battery',
            'role' => 'admin']));
    }

    public function test_a_code_question_is_added_with_its_test_cases(): void
    {
        $exam = Exam::factory()->code()->create();
        $this->postJson("/lms/exams/{$exam->id}/questions", [
            'body' => 'Sum two numbers', 'points' => '5', 'language' => 'python', 'starter_code' => "a, b = 1, 2\r\n",
            'test_cases' => [
                ['stdin' => "1 2\r\n", 'expected_stdout' => "3\n", 'points' => '2', 'hidden' => false],
                ['stdin' => '  ', 'expected_stdout' => '', 'points' => '3', 'hidden' => true],
            ],
        ])->assertOk()->assertJsonStructure(['id', 'message']);

        $question = Question::query()->sole();
        $this->assertSame(['code', "a, b = 1, 2\n"], [$question->type, $question->starter_code]);
        $cases = CodeTestCase::query()->orderBy('id')->get();
        $this->assertSame([["1 2\n", "3\n", 2.0, false], ['  ', '', 3.0, true]],
            $cases->map(fn ($c) => [$c->stdin, $c->expected_stdout, $c->points, $c->hidden])->all());
        $this->assertSame(2, AuditLog::query()->where('action', 'lms.test_case.create')->count());
    }

    public function test_an_mcq_question_is_added_with_its_options_and_one_correct_at_most(): void
    {
        $exam = Exam::factory()->create();
        $this->postJson("/lms/exams/{$exam->id}/questions", ['body' => '2 + 2?', 'points' => '1',
            'options' => [['body' => '4', 'is_correct' => true], ['body' => '5', 'is_correct' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('options');
        $this->assertSame([0, 0], [Question::count(), Option::count()]);

        $this->postJson("/lms/exams/{$exam->id}/questions", ['body' => '2 + 2?', 'points' => '1',
            'options' => [['body' => '4', 'is_correct' => true], ['body' => '5']]])->assertOk();
        $this->assertSame([['4', true], ['5', false]],
            Option::query()->orderBy('id')->get()->map(fn ($o) => [$o->body, $o->is_correct])->all());
    }

    public function test_a_bad_test_case_adds_nothing(): void
    {
        $exam = Exam::factory()->code()->create();
        $this->postJson("/lms/exams/{$exam->id}/questions", ['body' => 'x', 'points' => '1', 'language' => 'c',
            'test_cases' => [['stdin' => '1', 'expected_stdout' => '1']]])
            ->assertStatus(422)->assertJsonValidationErrors('test_cases.0.points');
        $this->assertSame([0, 0], [Question::count(), CodeTestCase::count()]);
    }

    public function test_the_builder_page_has_one_save_all_and_new_question_drafts(): void
    {
        $exam = Exam::factory()->code()->create();
        $this->get("/lms/exams/{$exam->id}")->assertOk()
            ->assertSee('data-save-all', false)->assertSee('id="q-draft"', false)->assertSee('+ Add question')
            ->assertDontSee('Save settings')->assertDontSee('>Add question</button>', false);
    }
}
