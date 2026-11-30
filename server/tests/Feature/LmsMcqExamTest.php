<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Lms\Services\AttemptSubmitter;
use App\Lms\Services\ExamPaper;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** LMS P2: the student MCQ page, autosave, server deadline and auto-grading (docs/plan/LMS_PLAN.md). */
class LmsMcqExamTest extends TestCase
{
    use RefreshDatabase;

    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        // without an admin every web request goes to the setup wizard
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        $this->exam = Exam::factory()->open()->pin('482913')->create(['duration_min' => 30]);
    }

    /** An MCQ with four options, the first of them correct. */
    private function question(float $points = 1, int $position = 0): Question
    {
        $question = Question::factory()->create(['exam_id' => $this->exam->id, 'points' => $points, 'position' => $position]);
        Option::factory()->correct()->create(['question_id' => $question->id]);
        Option::factory()->count(3)->create(['question_id' => $question->id]);

        return $question;
    }

    private function right(Question $q): int
    {
        return $q->options()->where('is_correct', true)->value('id');
    }

    private function wrong(Question $q): int
    {
        return $q->options()->where('is_correct', false)->orderBy('id')->value('id');
    }

    private function enter(): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $this->exam->id, 'student_number' => '2007001', 'pin' => '482913'])
            ->assertRedirect('/lms/exam');

        return Attempt::query()->whereRelation('student', 'student_number', '2007001')->sole();
    }

    private function save(Attempt $attempt, Question $q, ?int $option): TestResponse
    {
        return $this->postJson("/lms/attempts/{$attempt->id}/answers", ['question_id' => $q->id, 'option_id' => $option]);
    }

    public function test_answers_are_saved_one_at_a_time_and_shown_again(): void
    {
        $q = $this->question();
        $attempt = $this->enter();

        $this->save($attempt, $q, $this->wrong($q))->assertOk()->assertExactJson(['saved' => true, 'remaining_s' => 1800]);
        $this->save($attempt, $q, $this->right($q))->assertOk();
        $this->assertSame($this->right($q), Answer::query()->sole()->option_id);
        $html = (string) $this->get('/lms/exam')->assertOk()->assertSee('data-remaining="1800"', false)->getContent();
        $this->assertSame(1, preg_match_all('/<input type="radio"[^>]*\schecked/', $html));
        $this->assertMatchesRegularExpression('/value="'.$this->right($q).'"[^>]*\schecked/', $html);

        $this->save($attempt, $q, null)->assertOk();
        $this->assertNull(Answer::query()->sole()->option_id);
        $this->assertNull($attempt->refresh()->submitted_at);
    }

    public function test_the_page_never_says_which_option_is_correct(): void
    {
        $this->question();
        $this->enter();

        $html = $this->get('/lms/exam')->assertOk()->getContent();

        $this->assertStringNotContainsString('is_correct', $html);
        $this->assertDoesNotMatchRegularExpression('/\schecked/', $html);
    }

    public function test_grading_adds_points_and_applies_the_negative_mark(): void
    {
        $this->exam->update(['negative_mark' => 0.5]);
        [$a, $b, $c, $d] = [$this->question(2), $this->question(3), $this->question(1), $this->question(4)];
        $code = Question::factory()->code()->create(['exam_id' => $this->exam->id, 'points' => 10]);
        $attempt = $this->enter();
        $this->save($attempt, $a, $this->right($a))->assertOk();
        $this->save($attempt, $b, $this->right($b))->assertOk();
        $this->save($attempt, $c, $this->wrong($c))->assertOk();
        $this->save($attempt, $d, $this->wrong($d))->assertOk();
        $this->save($attempt, $d, null)->assertOk();   // cleared: no penalty

        $this->post("/lms/attempts/{$attempt->id}/submit")->assertRedirect('/lms/exam');

        $attempt->refresh();
        $this->assertSame(4.5, $attempt->score);
        $this->assertTrue($attempt->submitted_at->equalTo(now()));
        $scores = $attempt->answers()->pluck('auto_score', 'question_id');
        $this->assertEquals([$a->id => 2, $b->id => 3, $c->id => -0.5, $d->id => 0], $scores->all());
        $this->assertFalse($scores->has($code->id));
        $this->assertSame('student', AuditLog::query()->where('action', 'lms.submit')->sole()->details['by']);
    }

    public function test_without_negative_marking_a_wrong_answer_costs_nothing_and_a_total_is_never_negative(): void
    {
        [$a, $b] = [$this->question(2), $this->question(1)];
        $attempt = $this->enter();
        $this->save($attempt, $a, $this->wrong($a));
        $this->save($attempt, $b, $this->right($b));
        $this->assertSame(1.0, app(AttemptSubmitter::class)->submit($attempt, 'student')->score);

        $this->exam->update(['negative_mark' => 5]);
        $other = Attempt::factory()->create(['exam_id' => $this->exam->id]);
        Answer::query()->create(['attempt_id' => $other->id, 'question_id' => $a->id, 'option_id' => $this->wrong($a)]);

        $this->assertSame(0.0, app(AttemptSubmitter::class)->submit($other, 'student')->score);
    }

    public function test_a_submitted_attempt_takes_no_more_answers_and_is_not_regraded(): void
    {
        $q = $this->question();
        $attempt = $this->enter();
        $this->save($attempt, $q, $this->right($q));
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk()->assertExactJson(['submitted' => true]);
        $submitted = $attempt->refresh()->submitted_at;
        $this->travel(2)->minutes();

        $this->save($attempt, $q, $this->wrong($q))->assertStatus(409);
        $this->post("/lms/attempts/{$attempt->id}/submit")->assertRedirect('/lms/exam');

        $attempt->refresh();
        $this->assertSame([$this->right($q), 1.0], [Answer::query()->sole()->option_id, $attempt->score]);
        $this->assertTrue($attempt->submitted_at->equalTo($submitted));
        $this->assertSame(1, AuditLog::query()->where('action', 'lms.submit')->count());
        $this->get('/lms/exam')->assertOk()->assertSee('Your answers were submitted')->assertDontSee('data-question', false);
    }

    public function test_answers_are_refused_from_the_deadline_on_and_the_attempt_is_graded(): void
    {
        [$a, $b] = [$this->question(), $this->question()];
        $attempt = $this->enter();
        $this->travelTo($attempt->deadline_at->copy()->subSecond());
        $this->save($attempt, $a, $this->right($a))->assertOk()->assertJson(['remaining_s' => 1]);

        $this->travelTo($attempt->deadline_at);
        $this->save($attempt, $b, $this->right($b))->assertStatus(409);

        $attempt->refresh();
        $this->assertSame([1, 1.0], [Answer::count(), $attempt->score]);
        $this->assertTrue($attempt->submitted_at->equalTo($attempt->deadline_at));
    }

    public function test_opening_the_page_after_the_deadline_submits_at_the_deadline(): void
    {
        $this->question();
        $attempt = $this->enter();
        $this->travel(45)->minutes();

        $this->get('/lms/exam')->assertOk()->assertSee('Your answers were submitted');

        $this->assertTrue($attempt->refresh()->submitted_at->equalTo($attempt->deadline_at));
        $this->assertSame(0.0, $attempt->score);
    }

    public function test_the_scheduler_submits_overdue_attempts_only(): void
    {
        $q = $this->question();
        $overdue = Attempt::factory()->create(['exam_id' => $this->exam->id, 'deadline_at' => now()->subMinute()]);
        Answer::query()->create(['attempt_id' => $overdue->id, 'question_id' => $q->id, 'option_id' => $this->right($q)]);
        $running = Attempt::factory()->create(['exam_id' => $this->exam->id, 'deadline_at' => now()->addMinute()]);
        $this->exam->update(['status' => 'closed']);
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'xg-lms-autosubmit');
        $this->assertSame('* * * * *', $event?->expression);

        $event->run($this->app);

        $this->assertSame(1.0, $overdue->refresh()->score);
        $this->assertTrue($overdue->submitted_at->equalTo($overdue->deadline_at));
        $this->assertNull($running->refresh()->submitted_at);
    }

    public function test_only_the_attempts_own_questions_options_and_url_are_accepted(): void
    {
        $q = $this->question();
        $other = $this->question();
        $code = Question::factory()->code()->create(['exam_id' => $this->exam->id]);
        $foreign = Option::factory()->create();   // another exam
        $attempt = $this->enter();
        $someoneElse = Attempt::factory()->create(['exam_id' => $this->exam->id]);

        $this->save($attempt, $q, $this->right($other))->assertUnprocessable()->assertJsonValidationErrors('option_id');
        $this->save($attempt, $foreign->question, $foreign->id)->assertUnprocessable()->assertJsonValidationErrors('question_id');
        $this->save($attempt, $code, null)->assertUnprocessable()->assertJsonValidationErrors('question_id');
        $this->postJson("/lms/attempts/{$attempt->id}/answers", ['question_id' => $q->id])->assertJsonValidationErrors('option_id');
        $this->save($someoneElse, $q, $this->right($q))->assertForbidden();
        $this->postJson("/lms/attempts/{$someoneElse->id}/submit")->assertForbidden();

        $this->assertSame(0, Answer::count());
        $this->assertNull($someoneElse->refresh()->submitted_at);
    }

    public function test_answers_need_a_signed_in_student_and_an_open_exam(): void
    {
        $q = $this->question();
        $attempt = Attempt::factory()->create(['exam_id' => $this->exam->id]);
        $this->save($attempt, $q, $this->right($q))->assertUnauthorized();

        $mine = $this->enter();
        $this->exam->update(['status' => 'closed']);
        $this->save($mine, $q, $this->right($q))->assertUnauthorized();

        $this->assertSame(0, Answer::count());
    }

    public function test_the_shuffled_order_is_stable_per_attempt_and_differs_between_students(): void
    {
        foreach (range(1, 8) as $position) {
            $this->question(position: $position);
        }
        $first = Attempt::factory()->create(['id' => 101, 'exam_id' => $this->exam->id]);
        $second = Attempt::factory()->create(['id' => 102, 'exam_id' => $this->exam->id]);
        $order = fn (Attempt $a) => ExamPaper::for($a->fresh())->mapWithKeys(fn (Question $q) => [$q->id => $q->options->modelKeys()]);
        $natural = $this->exam->questions()->pluck('id')->all();

        $one = $order($first);
        $this->assertSame($one->all(), $order($first)->all());
        $this->assertNotSame($one->keys()->all(), $order($second)->keys()->all());
        $this->assertNotSame($natural, $one->keys()->all());
        $this->assertEqualsCanonicalizing($natural, $one->keys()->all());
        $this->assertTrue($one->contains(fn (array $ids) => $ids !== collect($ids)->sort()->values()->all()), 'options are shuffled');

        $this->exam->update(['shuffle' => false]);
        $plain = $order($first);
        $this->assertSame($natural, $plain->keys()->all());
        $this->assertTrue($plain->every(fn (array $ids) => $ids === collect($ids)->sort()->values()->all()));
    }

    public function test_the_page_shows_the_same_order_on_every_load(): void
    {
        foreach (range(1, 8) as $position) {
            $this->question(position: $position);
        }
        $attempt = $this->enter();
        $rendered = function (): array {
            preg_match_all('/value="(\d+)" data-question="(\d+)"/', (string) $this->get('/lms/exam')->getContent(), $m);

            return array_map(null, $m[2], $m[1]);
        };
        $expected = ExamPaper::for($attempt)->flatMap(fn (Question $q) => $q->options->map(
            fn (Option $o) => [(string) $q->id, (string) $o->id]))->all();

        $this->assertSame($expected, $rendered());
        $this->travel(3)->minutes();
        $this->assertSame($expected, $rendered());
    }
}
