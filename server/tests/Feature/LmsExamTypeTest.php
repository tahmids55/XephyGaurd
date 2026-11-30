<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** LMS: exam type (code playground or MCQ) and the student's language choice. */
class LmsExamTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        $this->teacher = User::create(['name' => 'Teacher', 'email' => 'ta@lab.test', 'password' => 'correct-horse-battery',
            'role' => 'assistant']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
    }

    /** @return array<string, mixed> */
    private function settings(array $overrides = []): array
    {
        return $overrides + ['title' => 'Lab 1', 'type' => 'code', 'duration_min' => 30, 'paste_policy' => 'allow_log',
            'negative_mark' => '0', 'shuffle' => '0', 'status' => 'draft'];
    }

    private function enter(Exam $exam): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007001', 'pin' => '482913'])
            ->assertRedirect('/lms/exam');

        return Attempt::query()->where('exam_id', $exam->id)->sole();
    }

    public function test_the_teacher_must_choose_the_exam_type(): void
    {
        $this->actingAs($this->teacher);
        $settings = $this->settings(['pin' => '482913']);
        unset($settings['type']);
        $this->post('/lms/exams', $settings)->assertSessionHasErrors('type');
        $this->post('/lms/exams', ['type' => 'essay'] + $settings)->assertSessionHasErrors('type');
        $this->assertSame(0, Exam::count());

        $this->post('/lms/exams', ['type' => 'code'] + $settings)->assertSessionHasNoErrors();
        $exam = Exam::query()->sole();
        $this->assertSame('code', $exam->type);
        $this->get('/lms/exams/'.$exam->id)->assertOk()->assertSee('Code playground')->assertSee('New questions');

        // the type can change only while the exam has no questions
        $this->put("/lms/exams/{$exam->id}", $this->settings(['type' => 'mcq']))->assertSessionHasNoErrors();
        $this->assertSame('mcq', $exam->refresh()->type);
        Question::factory()->create(['exam_id' => $exam->id]);
        $this->put("/lms/exams/{$exam->id}", $this->settings(['type' => 'code']))->assertSessionHasErrors('type');
        $this->assertSame('mcq', $exam->refresh()->type);
        // a locked type select is not sent: the rest still saves
        $settings = $this->settings(['title' => 'Quiz']);
        unset($settings['type']);
        $this->put("/lms/exams/{$exam->id}", $settings)->assertSessionHasNoErrors();
        $this->assertSame(['Quiz', 'mcq'], [$exam->refresh()->title, $exam->type]);
    }

    public function test_an_exam_with_a_question_of_the_other_type_cannot_be_opened(): void
    {
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->code()->create();
        Question::factory()->code()->create(['exam_id' => $exam->id]);
        $mcq = Question::factory()->create(['exam_id' => $exam->id]);
        Option::factory()->correct()->create(['question_id' => $mcq->id]);
        Option::factory()->create(['question_id' => $mcq->id]);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open']))
            ->assertSessionHasErrors(['status' => 'The exam cannot be opened. Question 2 is not a code question.']);
        $mcq->delete();
        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open']))->assertSessionHasNoErrors();
    }

    public function test_language_choice_is_saved_and_frozen_after_the_first_entry(): void
    {
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->code()->create();
        Question::factory()->code('python')->create(['exam_id' => $exam->id]);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['language_choice' => '1', 'languages' => ['java', 'c', 'ruby']]))
            ->assertSessionHasErrors('languages.2');
        $this->put("/lms/exams/{$exam->id}", $this->settings(['language_choice' => '1', 'languages' => ['java', 'c']]))
            ->assertSessionHasNoErrors();
        $this->assertSame([true, ['c', 'java']], [$exam->refresh()->language_choice, $exam->languages]);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['language_choice' => '1']))->assertSessionHasNoErrors();
        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open', 'language_choice' => '1']))
            ->assertSessionHasErrors(['status' => 'The exam cannot be opened. Tick at least one language students may choose.']);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['language_choice' => '1', 'languages' => ['cpp', 'python']]))->assertSessionHasNoErrors();
        Attempt::factory()->create(['exam_id' => $exam->id]);
        $this->put("/lms/exams/{$exam->id}", $this->settings(['language_choice' => '0']))->assertSessionHasErrors('languages');
        // the same choice sent again is not a change
        $this->put("/lms/exams/{$exam->id}", $this->settings(['title' => 'Renamed', 'language_choice' => '1', 'languages' => ['python', 'cpp']]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', ['cpp', 'python']], [$exam->refresh()->title, $exam->languages]);
    }

    public function test_a_student_chooses_an_allowed_language_and_run_uses_it(): void
    {
        config(['xephyguard.piston_url' => 'http://127.0.0.1:2000']);
        Http::fake(['http://127.0.0.1:2000/*' => Http::response(['language' => 'c++', 'version' => '10.2.0',
            'run' => ['stdout' => "hi\n", 'stderr' => '', 'code' => 0, 'signal' => null, 'message' => null, 'status' => null,
                'cpu_time' => 1, 'wall_time' => 2]])]);
        $exam = Exam::factory()->code()->open()->pin('482913')
            ->create(['language_choice' => true, 'languages' => ['c', 'cpp'], 'shuffle' => false]);
        $question = Question::factory()->code('python')->create(['exam_id' => $exam->id]);
        $attempt = $this->enter($exam);
        $url = "/lms/attempts/{$attempt->id}/language";

        // python is the question's language but not allowed here: the first allowed one is used
        $this->withoutVite()->get('/lms/exam')->assertOk()->assertSee('data-language="'.$question->id.'"', false)
            ->assertSee('"language":"c"', false)->assertSee('main.c');
        $this->postJson($url, ['question_id' => $question->id, 'language' => 'python'])->assertStatus(422)->assertJsonValidationErrors('language');
        $this->postJson($url, ['question_id' => $question->id, 'language' => 'cpp'])->assertOk()->assertJson(['language' => 'cpp']);
        $this->assertSame('cpp', Answer::query()->where('attempt_id', $attempt->id)->value('language'));

        $this->postJson("/lms/attempts/{$attempt->id}/run", ['question_id' => $question->id, 'code' => 'int main(){}'])
            ->assertOk()->assertJson(['language' => 'cpp']);
        $this->assertSame('cpp', Run::query()->sole()->language);
        $this->withoutVite()->get('/lms/exam')->assertSee('"language":"cpp"', false)->assertSee('main.cpp');

        $attempt->update(['locked' => true]);
        $this->postJson($url, ['question_id' => $question->id, 'language' => 'c'])->assertStatus(423);
        $attempt->update(['locked' => false]);
        $this->travelTo($attempt->deadline_at);
        $this->postJson($url, ['question_id' => $question->id, 'language' => 'c'])->assertStatus(409);
        $this->assertSame('cpp', Answer::query()->where('attempt_id', $attempt->id)->value('language'));
    }

    public function test_without_language_choice_the_question_language_is_fixed(): void
    {
        $exam = Exam::factory()->code()->open()->pin('482913')->create();
        $question = Question::factory()->code('java')->create(['exam_id' => $exam->id]);
        $attempt = $this->enter($exam);

        $this->withoutVite()->get('/lms/exam')->assertOk()->assertSee('Main.java')
            ->assertDontSee('data-language="'.$question->id.'"', false);
        $this->postJson("/lms/attempts/{$attempt->id}/language", ['question_id' => $question->id, 'language' => 'python'])
            ->assertStatus(422);
    }

    public function test_each_exam_page_shows_only_its_own_kind_of_question(): void
    {
        $exam = Exam::factory()->open()->pin('482913')->create();     // MCQ
        $mcq = Question::factory()->create(['exam_id' => $exam->id, 'body' => 'Pick one']);
        Option::factory()->correct()->create(['question_id' => $mcq->id]);
        Question::factory()->code()->create(['exam_id' => $exam->id, 'body' => 'Write code']);
        $this->enter($exam);

        $this->get('/lms/exam')->assertOk()->assertSee('Pick one')->assertDontSee('Write code')
            ->assertDontSee('data-editor', false)->assertDontSee('lms-ide-page', false);
    }
}
