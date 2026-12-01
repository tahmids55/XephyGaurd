<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Attempt;
use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** LMS P2: the staff exam builder (docs/plan/LMS_PLAN.md). */
class LmsExamBuilderTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        $this->teacher = User::create(['name' => 'Teacher', 'email' => 'ta@lab.test', 'password' => 'correct-horse-battery',
            'role' => 'assistant']);
    }

    /** @return array<string, mixed> */
    private function settings(array $overrides = []): array
    {
        return $overrides + ['title' => 'Quiz 1', 'type' => 'mcq', 'duration_min' => 30, 'paste_policy' => 'block_log', 'negative_mark' => '0.25',
            'shuffle' => '1', 'status' => 'draft'];
    }

    public function test_an_assistant_builds_opens_and_deletes_an_exam(): void
    {
        $this->actingAs($this->teacher);
        $this->post('/lms/exams', $this->settings(['pin' => '482913']))->assertRedirect()->assertSessionHasNoErrors();
        $exam = Exam::query()->sole();
        $this->assertSame(['Quiz 1', 'draft', 30, 'block_log', 0.25, true],
            [$exam->title, $exam->status, $exam->duration_min, $exam->paste_policy, $exam->negative_mark, $exam->shuffle]);
        $this->assertTrue($exam->checkPin('482913'));

        $this->post("/lms/exams/{$exam->id}/questions", ['type' => 'mcq', 'body' => '2 + 2?', 'points' => '2'])->assertSessionHasNoErrors();
        $mcq = Question::query()->sole();
        $this->post("/lms/questions/{$mcq->id}/options", ['body' => '3', 'is_correct' => '1'])->assertSessionHasNoErrors();
        $this->post("/lms/questions/{$mcq->id}/options", ['body' => '4', 'is_correct' => '1'])->assertSessionHasNoErrors();
        [$three, $four] = Option::query()->orderBy('id')->get()->all();
        $this->assertSame([false, true], [$three->is_correct, $four->is_correct], 'one correct option at a time');
        $this->put("/lms/options/{$three->id}", ['body' => 'three'])->assertSessionHasNoErrors();
        $this->assertSame('three', $three->refresh()->body);

        // code questions live in a code playground exam
        $this->post('/lms/exams', $this->settings(['title' => 'Lab 1', 'type' => 'code', 'pin' => '482913']))->assertSessionHasNoErrors();
        $lab = Exam::query()->where('title', 'Lab 1')->sole();
        $this->assertTrue($lab->isCode());
        $this->post("/lms/exams/{$lab->id}/questions", ['type' => 'mcq', 'body' => 'Add two numbers', 'points' => '5',
            'language' => 'python', 'starter_code' => "    indented()\r\n"])->assertSessionHasNoErrors();
        $code = Question::query()->where('type', 'code')->sole();   // the exam's type wins over a posted one
        $this->assertSame(["    indented()\n", 1], [$code->starter_code, $code->position]);
        $this->post("/lms/questions/{$code->id}/test-cases", ['stdin' => "1 2\r\n", 'expected_stdout' => "3\r\n", 'points' => '5', 'hidden' => '1'])
            ->assertSessionHasNoErrors();
        $case = CodeTestCase::query()->sole();
        $this->assertSame(["1 2\n", "3\n", true], [$case->stdin, $case->expected_stdout, $case->hidden], 'newlines are kept');
        $this->put("/lms/test-cases/{$case->id}", ['stdin' => '', 'expected_stdout' => '', 'points' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['', '', false], [$case->refresh()->stdin, $case->expected_stdout, $case->hidden]);

        $this->put("/lms/questions/{$mcq->id}", ['body' => 'What is 2 + 2?', 'points' => '3'])->assertSessionHasNoErrors();
        $this->assertSame(['What is 2 + 2?', 3.0, 1], [$mcq->refresh()->body, $mcq->points, $mcq->position]);

        $this->get('/lms/exams')->assertOk()->assertSee('Quiz 1');
        $this->get("/lms/exams/{$exam->id}")->assertOk()->assertSee('What is 2 + 2?')->assertDontSee('Add two numbers')->assertSee('Add option');
        $this->get("/lms/exams/{$lab->id}")->assertOk()->assertSee('Add two numbers')->assertSee('Add test case');

        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open']))->assertSessionHasNoErrors();
        $this->assertTrue($exam->refresh()->isOpen());
        $this->assertTrue($exam->checkPin('482913'), 'an empty PIN field keeps the PIN');
        $this->get("/lms/exams/{$exam->id}")->assertOk()->assertDontSee('Add option');

        $this->put("/lms/exams/{$exam->id}", $this->settings(['pin' => '999111']))->assertSessionHasNoErrors();
        $this->assertTrue($exam->refresh()->checkPin('999111'));
        $update = AuditLog::query()->where('action', 'lms.exam.update')->latest('id')->first();
        $this->assertContains('pin', $update->details['changed']);
        $this->assertStringNotContainsString('999111', (string) json_encode($update->details));
        $this->assertSame($this->teacher->id, $update->user_id);

        $this->delete("/lms/test-cases/{$case->id}")->assertSessionHasNoErrors();
        $this->delete("/lms/options/{$three->id}")->assertSessionHasNoErrors();
        $this->delete("/lms/questions/{$code->id}")->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 0], [Question::count(), Option::count(), CodeTestCase::count()]);
        $this->delete("/lms/exams/{$exam->id}")->assertRedirect('/lms/exams');
        $this->assertSame([1, 0, 0], [Exam::count(), Question::count(), Option::count()]);
    }

    public function test_an_incomplete_exam_cannot_be_opened(): void
    {
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->create();
        $open = fn () => $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open']));

        $open()->assertSessionHasErrors('status');
        $question = Question::factory()->create(['exam_id' => $exam->id]);
        Option::factory()->correct()->create(['question_id' => $question->id]);
        $open()->assertSessionHasErrors('status');   // one option
        $second = Option::factory()->create(['question_id' => $question->id]);
        Option::query()->whereKeyNot($second->id)->update(['is_correct' => false]);
        $open()->assertSessionHasErrors('status');   // no correct option
        $this->assertSame('draft', $exam->refresh()->status);

        $second->update(['is_correct' => true]);
        $open()->assertSessionHasNoErrors();
        $this->assertSame('open', $exam->refresh()->status);
    }

    public function test_questions_are_frozen_outside_draft_and_after_the_first_entry(): void
    {
        $this->actingAs($this->teacher);
        $option = Option::factory()->correct()->create();
        $question = $option->question;
        $exam = $question->exam;
        $edits = fn () => [
            $this->post("/lms/exams/{$exam->id}/questions", ['type' => 'mcq', 'body' => 'new', 'points' => 1]),
            $this->put("/lms/questions/{$question->id}", ['body' => 'changed', 'points' => 1]),
            $this->delete("/lms/questions/{$question->id}"),
            $this->post("/lms/questions/{$question->id}/options", ['body' => 'new']),
            $this->put("/lms/options/{$option->id}", ['body' => 'changed']),
            $this->delete("/lms/options/{$option->id}"),
        ];

        $exam->update(['status' => 'open']);
        foreach ($edits() as $response) {
            $response->assertSessionHasErrors('exam');
        }

        $exam->update(['status' => 'draft']);
        Attempt::factory()->create(['exam_id' => $exam->id]);
        foreach ($edits() as $response) {
            $response->assertSessionHasErrors('exam');
        }
        $this->assertSame([1, 1, true], [Question::count(), Option::count(), $option->refresh()->is_correct]);

        $same = $this->settings(['title' => $exam->title, 'negative_mark' => '0']);
        $this->put("/lms/exams/{$exam->id}", ['negative_mark' => '1'] + $same)->assertSessionHasErrors('negative_mark');
        $this->put("/lms/exams/{$exam->id}", ['shuffle' => '0'] + $same)->assertSessionHasErrors('negative_mark');
        // the frozen form sends neither field
        $frozen = $same;
        unset($frozen['shuffle'], $frozen['negative_mark']);
        $this->put("/lms/exams/{$exam->id}", ['title' => 'Renamed'] + $frozen)->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', true, 0.0], [$exam->refresh()->title, $exam->shuffle, $exam->negative_mark]);
        $this->delete("/lms/exams/{$exam->id}")->assertSessionHasErrors('exam');
        $this->assertSame(1, Exam::count());
    }

    public function test_the_start_time_is_entered_in_the_lab_timezone(): void
    {
        Setting::put('timezone', 'Asia/Dhaka');
        $this->actingAs($this->teacher);

        $this->post('/lms/exams', $this->settings(['pin' => '482913', 'starts_at' => '2026-12-01T09:00']))->assertSessionHasNoErrors();

        $exam = Exam::query()->sole();
        $this->assertSame('2026-12-01 03:00', $exam->starts_at->copy()->utc()->format('Y-m-d H:i'));
        $this->get("/lms/exams/{$exam->id}")->assertSee('value="2026-12-01T09:00"', false);
    }

    public function test_option_and_test_case_belong_to_their_question_type(): void
    {
        $this->actingAs($this->teacher);
        $mcq = Question::factory()->create();
        $code = Question::factory()->code()->create();

        $this->post("/lms/questions/{$code->id}/options", ['body' => 'x'])->assertNotFound();
        $this->post("/lms/questions/{$mcq->id}/test-cases", ['expected_stdout' => 'x', 'points' => 1])->assertNotFound();
    }

    public function test_the_builder_is_for_staff_only(): void
    {
        $exam = Exam::factory()->open()->pin('482913')->create();

        $this->get('/lms/exams')->assertRedirect('/login');
        $this->post('/lms/exams', [])->assertRedirect('/login');
        // a signed-in student's exam session does not open staff pages
        Student::create(['student_number' => '2007009', 'name' => 'S', 'login' => 's2007009']);
        $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007009', 'pin' => '482913'])->assertRedirect('/lms/exam');
        $this->get("/lms/exams/{$exam->id}")->assertRedirect('/login');
    }

    public function test_start_now_lets_students_in_whatever_start_time_was_set(): void
    {
        $this->freezeSecond();   // the pages show the exact seconds left
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->open()->pin('482913')->create(['starts_at' => now()->addHours(6)]);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        $enter = fn () => $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007001', 'pin' => '482913']);

        // before: refused with the time left; the pages count down from the server's seconds
        $enter()->assertSessionHasErrors(['exam_id' => 'This exam has not started yet. It starts in 360 min.']);
        $this->get('/lms/exams')->assertSee('data-starts-in="21600"', false)->assertSee('Start now');
        $this->get("/lms/exams/{$exam->id}")->assertSee('data-starts-in="21600"', false)
            ->assertSee(route('lms.exams.start', $exam, false), false);
        $this->get('/lms/login')->assertSee('data-starts-in="21600"', false)->assertSee('data-exam-countdown', false);

        $this->post("/lms/exams/{$exam->id}/start")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($exam->refresh()->hasStarted());
        $this->assertSame('open', $exam->status);
        $audit = AuditLog::query()->where('action', 'lms.exam.start')->sole();
        $this->assertSame('open', $audit->details['before']['status']);
        $this->get("/lms/exams/{$exam->id}")->assertDontSee(route('lms.exams.start', $exam, false), false);

        $enter()->assertSessionHasNoErrors()->assertRedirect('/lms/exam');
    }

    public function test_start_now_opens_a_complete_draft_but_not_an_incomplete_or_closed_exam(): void
    {
        $this->actingAs($this->teacher);
        $draft = Exam::factory()->create(['starts_at' => now()->addDay()]);
        $this->post("/lms/exams/{$draft->id}/start")->assertSessionHasErrors('status');   // no questions
        $this->assertSame('draft', $draft->refresh()->status);

        $question = Question::factory()->create(['exam_id' => $draft->id]);
        Option::factory()->correct()->create(['question_id' => $question->id]);
        Option::factory()->create(['question_id' => $question->id]);
        $this->post("/lms/exams/{$draft->id}/start")->assertSessionHasNoErrors();
        $this->assertSame(['open', true], [$draft->refresh()->status, $draft->hasStarted()]);

        $closed = Exam::factory()->create(['status' => 'closed', 'starts_at' => now()->addDay()]);
        $this->post("/lms/exams/{$closed->id}/start")->assertSessionHasErrors('status');
        $this->assertSame('closed', $closed->refresh()->status);
    }

    public function test_opening_without_a_start_time_records_when_it_opened(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->create(['starts_at' => null, 'duration_min' => 30]);
        $question = $exam->questions()->create(['type' => 'mcq', 'body' => 'Q', 'points' => 1]);
        $question->options()->createMany([['body' => 'a', 'is_correct' => true], ['body' => 'b']]);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'open']))->assertSessionHasNoErrors();

        $this->assertTrue($exam->refresh()->starts_at->equalTo(now()));
        $this->assertTrue($exam->endsAt()->equalTo(now()->addMinutes(30)));
    }

    public function test_closing_an_exam_submits_everyone_still_writing(): void
    {
        $this->actingAs($this->teacher);
        $exam = Exam::factory()->open()->create(['duration_min' => 30]);
        $writing = Attempt::factory()->create(['exam_id' => $exam->id]);
        $done = Attempt::factory()->create(['exam_id' => $exam->id, 'submitted_at' => now()->subMinute()]);
        $this->get("/lms/exams/{$exam->id}")->assertOk()->assertSee('data-writing="1"', false);

        $this->put("/lms/exams/{$exam->id}", $this->settings(['status' => 'closed', 'negative_mark' => '0']))
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, '1 student was still writing'));

        $this->assertNotNull($writing->refresh()->submitted_at);
        $this->assertTrue($done->refresh()->submitted_at->equalTo($done->getOriginal('submitted_at')));
        $this->assertSame(1, AuditLog::query()->where('action', 'lms.submit')->where('details->by', 'teacher')->count());
    }

    public function test_the_settings_form_carries_the_lab_offset_for_the_timezone_check(): void
    {
        Setting::put('timezone', 'Asia/Dhaka');
        $this->actingAs($this->teacher);

        $this->get('/lms/exams')->assertSee('data-lab-tz="Asia/Dhaka" data-lab-offset="360"', false);
    }
}
