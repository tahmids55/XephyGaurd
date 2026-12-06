<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Http\Controllers\ResultsController;
use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Lms\Services\AttemptReview;
use App\Lms\Services\CodeGrader;
use App\Lms\Services\OutputMatch;
use App\Lms\Services\RunResult;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Lab;
use App\Models\Pc;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** LMS P6: grading through Piston, the review page, the teacher's override and the CSV export. */
class LmsGradingTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Exam $exam;

    private Question $question;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['xephyguard.piston_url' => 'http://127.0.0.1:2000']);
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        $this->teacher = User::create(['name' => 'Tess Teacher', 'email' => 'tess@lab.test', 'password' => 'correct-horse-battery',
            'role' => 'assistant']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        $this->exam = Exam::factory()->code()->open()->pin('482913')->create(['duration_min' => 30]);
        $this->question = Question::factory()->code('python')->create(['exam_id' => $this->exam->id, 'starter_code' => '']);
        // a doubling program: three cases worth 2 + 3 + 5
        foreach ([['2', "4\n", 2, false], ['5', "10\n", 3, true], ['7', "15\n", 5, true]] as [$in, $out, $points, $hidden]) {
            CodeTestCase::factory()->create(['question_id' => $this->question->id, 'stdin' => $in, 'expected_stdout' => $out,
                'points' => $points, 'hidden' => $hidden]);
        }
    }

    /** Fakes Piston as a program that prints twice its input, with Windows line ends and trailing spaces. */
    /** While true, the fake Piston answers HTTP 500. */
    private bool $pistonDown = false;

    private function piston(string $status = ''): void
    {
        Http::fake(function (HttpRequest $request) use ($status) {
            if ($this->pistonDown) {
                return Http::response(['message' => 'down'], 500);
            }
            $n = (int) $request['stdin'];

            return Http::response(['language' => 'python', 'version' => '3.12.0', 'run' => [
                'stdout' => ($n * 2)."  \r\n\r\n", 'stderr' => '', 'code' => $status === 'RE' ? 1 : 0, 'signal' => null,
                'message' => null, 'status' => $status === '' ? null : $status, 'cpu_time' => 10, 'wall_time' => 20]]);
        });
    }

    private function enter(): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $this->exam->id, 'student_number' => '2007001', 'pin' => '482913'])
            ->assertRedirect('/lms/exam');

        return Attempt::query()->where('exam_id', $this->exam->id)->sole();
    }

    /** A written answer and a submit (the grade job runs at once: the test queue is sync). */
    private function submitWith(string $code): Attempt
    {
        $attempt = $this->enter();
        Answer::query()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'code' => $code]);
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk();

        return $attempt->refresh();
    }

    // ---- grading ----

    public function test_grading_sums_the_points_of_the_passing_test_cases(): void
    {
        $this->piston();
        $attempt = $this->submitWith("print(int(input()) * 2)\n");

        // 4 and 10 match (CRLF, trailing spaces and blank lines ignored); 14 is not 15
        $this->assertSame(5.0, $attempt->score);
        $this->assertNotNull($attempt->graded_at);
        $this->assertNull($attempt->grade_error);
        $this->assertSame(5.0, Answer::query()->where('attempt_id', $attempt->id)->value('auto_score') + 0.0);
        $runs = Run::query()->where('kind', 'grade')->orderBy('test_case_id')->get();
        $this->assertSame([true, true, false], $runs->pluck('passed')->all());
        $this->assertSame(['2', '5', '7'], $runs->pluck('stdin')->all());
        $this->assertSame(['ok', 'ok', 'ok'], $runs->pluck('status')->all());
        $this->assertSame(['print(int(input()) * 2)'."\n"], Http::recorded()->map(fn ($r) => $r[0]['files'][0]['content'])->unique()->values()->all());
        $this->assertTrue(AuditLog::query()->where('action', 'lms.grade')->where('subject_id', $attempt->id)->exists());
    }

    public function test_a_program_that_fails_scores_nothing_even_with_the_right_output(): void
    {
        $this->piston('RE');
        $attempt = $this->submitWith("print(int(input()) * 2)\nraise SystemExit(1)\n");

        $this->assertSame(0.0, $attempt->score);
        $this->assertSame(['runtime_error'], Run::query()->where('kind', 'grade')->pluck('status')->unique()->values()->all());
    }

    public function test_blank_code_is_not_run_and_scores_zero(): void
    {
        $this->piston();
        $attempt = $this->submitWith("  \n");

        $this->assertSame(0.0, $attempt->score);
        $this->assertNotNull($attempt->graded_at);
        Http::assertNothingSent();
    }

    public function test_a_runner_failure_never_fails_the_submit_and_grade_again_recovers(): void
    {
        $this->piston();
        $this->pistonDown = true;
        $attempt = $this->submitWith("print(int(input()) * 2)\n");

        $this->assertNotNull($attempt->submitted_at);
        $this->assertNull($attempt->graded_at);
        $this->assertStringStartsWith('Grading failed:', (string) $attempt->grade_error);

        $this->pistonDown = false;
        $this->actingAs($this->teacher)->post("/lms/exams/{$this->exam->id}/grade", ['attempt_id' => $attempt->id])
            ->assertSessionHasNoErrors();
        $attempt->refresh();
        $this->assertSame(5.0, $attempt->score);
        $this->assertNull($attempt->grade_error);
        $this->assertTrue(AuditLog::query()->where('action', 'lms.grade.again')->exists());
    }

    public function test_grading_resumes_without_running_a_graded_case_again(): void
    {
        $this->piston();
        $attempt = $this->submitWith("print(int(input()) * 2)\n");
        Http::assertSentCount(3);

        Run::query()->where('kind', 'grade')->orderByDesc('id')->first()->delete();   // as if the last slice was cut short
        $this->assertTrue(app(CodeGrader::class)->grade($attempt->refresh()));
        Http::assertSentCount(4);   // only the missing case ran
        $this->assertSame(5.0, $attempt->refresh()->score);
    }

    public function test_output_comparison_ignores_only_line_ends_and_trailing_whitespace(): void
    {
        $this->assertTrue(OutputMatch::equal("a b\n1\n", "a b  \r\n1\t\r\n\r\n\n"));
        $this->assertTrue(OutputMatch::equal("a\r\n\r\nb\r\n", "a\n\nb\n"));
        $this->assertTrue(OutputMatch::equal("a\rb\r", "a\r\nb\r\n"));
        $this->assertTrue(OutputMatch::equal('', "\r\n\r\n"));
        $this->assertTrue(OutputMatch::equal('', " \t\r\n"));
        $this->assertFalse(OutputMatch::equal("a b\n", "a  b\r\n"));
        $this->assertFalse(OutputMatch::equal("a\nb\n", "a\r\n\r\nb\r\n"));
        $this->assertFalse(OutputMatch::equal("x\n", " x\r\n"));
        $this->assertFalse(OutputMatch::passes(new RunResult("x\r\n", '', 0, 1, 'ok', true), "x\n"));   // cut output
        $this->assertFalse(OutputMatch::passes(new RunResult("x\r\n", '', 1, 1, 'runtime_error', false), "x\n"));
    }

    public function test_grading_and_review_normalize_crlf_across_runner_output_stdin_expected_and_code(): void
    {
        $exam = Exam::factory()->code()->open()->pin('551122')->create(['duration_min' => 30]);
        $q = Question::factory()->code('c')->create(['exam_id' => $exam->id, 'starter_code' => '']);
        // Mix of LF and CRLF expected_stdout + CRLF stdin + empty expected output.
        $c1 = CodeTestCase::factory()->create(['question_id' => $q->id, 'stdin' => "1\r\n2\r\n", 'expected_stdout' => "line 1\n\nline 2\n", 'points' => 4, 'hidden' => false]);
        $c2 = CodeTestCase::factory()->create(['question_id' => $q->id, 'stdin' => "empty\r\n", 'expected_stdout' => "\r\n", 'points' => 3, 'hidden' => true]);
        $c3 = CodeTestCase::factory()->create(['question_id' => $q->id, 'stdin' => "bad\r\n", 'expected_stdout' => "ok\r\n", 'points' => 3, 'hidden' => true]);

        Http::fake(function (HttpRequest $request) {
            return match ($request['stdin']) {
                "1\n2\n" => Http::response(['language' => 'c', 'version' => '16.2.0', 'run' => [
                    'stdout' => "line 1 \r\n\r\nline 2\t\r\n\r\n", 'stderr' => "warn 1\r\nwarn 2\r\n",
                    'code' => 0, 'signal' => null, 'message' => null, 'status' => null, 'wall_time' => 15]]),
                "empty\n" => Http::response(['language' => 'c', 'version' => '16.2.0', 'run' => [
                    'stdout' => "  \r\n\r\n", 'stderr' => '', 'code' => 0, 'signal' => null, 'message' => null, 'status' => null, 'wall_time' => 8]]),
                default => Http::response(['language' => 'c', 'version' => '16.2.0', 'run' => [
                    'stdout' => "wrong\r\n", 'stderr' => "err\r\n", 'code' => 0, 'signal' => null, 'message' => null, 'status' => null, 'wall_time' => 9]]),
            };
        });

        $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007001', 'pin' => '551122'])->assertRedirect('/lms/exam');
        $attempt = Attempt::query()->where('exam_id', $exam->id)->sole();
        // Stored code contains CRLF; CodeGrader and AttemptReview must hash the same LF-normalized source.
        Answer::query()->create(['attempt_id' => $attempt->id, 'question_id' => $q->id, 'code' => "int main() {\r\n    return 0;\r\n}\r\n"]);
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk();

        $attempt->refresh();
        $this->assertSame(7.0, $attempt->score);
        $runs = Run::query()->where('attempt_id', $attempt->id)->where('kind', 'grade')->orderBy('test_case_id')->get()->keyBy('test_case_id');
        $this->assertTrue($runs[$c1->id]->passed);
        $this->assertTrue($runs[$c2->id]->passed);
        $this->assertFalse($runs[$c3->id]->passed);

        // Runner outputs, stderr and stdin are stored with LF only (no stray CR from Windows runner).
        foreach ($runs as $run) {
            $this->assertStringNotContainsString("\r", (string) $run->stdout);
            $this->assertStringNotContainsString("\r", (string) $run->stderr);
            $this->assertStringNotContainsString("\r", (string) $run->stdin);
        }
        $this->assertSame("warn 1\nwarn 2\n", $runs[$c1->id]->stderr);

        // Every grade run is matched on the review page even though the raw answer had CRLF.
        $review = app(AttemptReview::class)->build($attempt);
        $this->assertCount(3, array_filter(array_column($review['items'][0]['tests'], 'run')));
    }

    public function test_an_mcq_paper_is_graded_at_submit(): void
    {
        $exam = Exam::factory()->open()->pin('482913')->create(['duration_min' => 30]);
        $question = Question::factory()->create(['exam_id' => $exam->id, 'type' => 'mcq', 'points' => 2]);
        $right = Option::factory()->create(['question_id' => $question->id, 'is_correct' => true]);
        Option::factory()->create(['question_id' => $question->id, 'is_correct' => false]);
        $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007001', 'pin' => '482913']);
        $attempt = Attempt::query()->where('exam_id', $exam->id)->sole();
        $this->postJson("/lms/attempts/{$attempt->id}/answers", ['question_id' => $question->id, 'option_id' => $right->id])->assertOk();
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk();

        $attempt->refresh();
        $this->assertSame([2.0, true], [$attempt->score, $attempt->graded_at !== null]);
    }

    // ---- override ----

    public function test_the_teachers_score_overrides_the_automatic_one(): void
    {
        $this->piston();
        $attempt = $this->submitWith("print(int(input()) * 2)\n");
        $this->actingAs($this->teacher);

        $this->post("/lms/exams/{$this->exam->id}/review/{$attempt->id}/score", ['teacher_score' => '9.5', 'comment' => 'Fixed off-by-one by hand'])
            ->assertSessionHasNoErrors();
        $attempt->refresh();
        $this->assertSame([5.0, 9.5, 9.5, 'Fixed off-by-one by hand'], [$attempt->score, $attempt->teacher_score, $attempt->finalScore(), $attempt->comment]);
        $log = AuditLog::query()->where('action', 'lms.score.override')->sole();
        $this->assertEquals(['from' => null, 'to' => 9.5, 'auto' => 5, 'comment_changed' => true], $log->details);
        $this->assertSame($this->teacher->id, $log->user_id);

        // grading again keeps the teacher's score; clearing it makes the automatic one count again
        $this->post("/lms/exams/{$this->exam->id}/grade")->assertSessionHasNoErrors();
        $this->assertSame(9.5, $attempt->refresh()->finalScore());
        $this->post("/lms/exams/{$this->exam->id}/review/{$attempt->id}/score", ['teacher_score' => '', 'comment' => ''])->assertSessionHasNoErrors();
        $this->assertSame(5.0, $attempt->refresh()->finalScore());

        $this->post("/lms/exams/{$this->exam->id}/review/{$attempt->id}/score", ['teacher_score' => '-1'])->assertSessionHasErrors('teacher_score');
    }

    public function test_no_override_before_the_student_submits(): void
    {
        $attempt = $this->enter();
        $this->actingAs($this->teacher)->post("/lms/exams/{$this->exam->id}/review/{$attempt->id}/score", ['teacher_score' => '3'])
            ->assertSessionHasErrors('teacher_score');
        $this->assertNull($attempt->refresh()->teacher_score);
    }

    // ---- export ----

    public function test_the_csv_export_has_the_documented_columns(): void
    {
        $this->piston();
        $attempt = $this->submitWith("print(int(input()) * 2)\n");
        Student::query()->where('student_number', '2007001')->update(['name' => '=HYPERLINK("http://x")']);
        $attempt->update(['teacher_score' => 6, 'comment' => '+ok']);
        AttemptEvent::factory()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'paste_count' => 2, 'flag_count' => 1]);
        Question::factory()->code('python')->create(['exam_id' => $this->exam->id, 'position' => 5]);   // never answered

        $response = $this->actingAs($this->teacher)->get("/lms/exams/{$this->exam->id}/results.csv")->assertOk();
        $rows = array_map('str_getcsv', array_filter(explode("\n", $response->streamedContent())));

        $this->assertSame([...ResultsController::CSV_COLUMNS, 'q1', 'q2', ...ResultsController::CSV_TRAILING], $rows[0]);
        $this->assertSame(['student_number', 'student_name', 'pc', 'started_at', 'submitted_at', 'graded', 'auto_score',
            'teacher_score', 'final_score', 'max_score', 'q1', 'q2', 'pastes', 'flags', 'comment'], $rows[0]);
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame(['2007001', '\'=HYPERLINK("http://x")', 'yes', '5', '6', '6', '10', '5', '', '2', '1', "'+ok"],
            [$row['student_number'], $row['student_name'], $row['graded'], $row['auto_score'], $row['teacher_score'],
                $row['final_score'], $row['max_score'], $row['q1'], $row['q2'], $row['pastes'], $row['flags'], $row['comment']]);
        $this->assertCount(2, $rows);
        $this->assertTrue(AuditLog::query()->where('action', 'lms.export_csv')->exists());
    }

    // ---- review page ----

    public function test_the_review_shows_pastes_traced_into_the_final_code_runs_flags_and_the_pcs_alerts(): void
    {
        $lab = Lab::create(['name' => 'Lab']);
        $pc = Pc::create(['lab_id' => $lab->id, 'name' => 'PC-07', 'hostname' => 'pc-07', 'ip' => '192.168.10.27']);
        $other = Pc::create(['lab_id' => $lab->id, 'name' => 'PC-08', 'hostname' => 'pc-08', 'ip' => '192.168.10.28']);
        $this->piston();
        $attempt = $this->enter();
        $attempt->update(['pc_id' => $pc->id]);
        $final = "n = int(input())\nprint(n * 2)  # doubled\n";
        Answer::query()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'code' => $final]);
        AttemptEvent::factory()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'paste_count' => 1,
            'flag_count' => 1, 'flags' => [['type' => 'bulk_insert', 'seq' => 3, 'kind' => 'type', 'chars' => 22]],
            'batch' => ['ticks' => [['seq' => 3, 't' => 1_780_000_003_000, 'ops' => [['at' => 0, 'del' => 0, 'ins' => $final, 'kind' => 'paste']]]],
                'pastes' => [['seq' => 3, 'at' => 0, 'text' => "print(n * 2)  # doubled\nunused_helper_line()\n}", 'via' => 'paste',
                    'source' => 'external', 'blocked' => false, 'chars' => 45, 'lines' => 3]]]]);
        Run::factory()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'kind' => 'student',
            'stdout' => "STUDENT-RUN-OUTPUT\n", 'status' => 'ok']);
        Alert::withoutEvents(function () use ($pc, $other) {
            Alert::create(['pc_id' => $pc->id, 'rule_id' => 'ai.chatgpt', 'severity' => 'high', 'title' => 'ChatGPT opened', 'occurred_at' => now()->addMinute()]);
            Alert::create(['pc_id' => $pc->id, 'rule_id' => 'old', 'severity' => 'high', 'title' => 'Before the exam', 'occurred_at' => now()->subHour()]);
            Alert::create(['pc_id' => $other->id, 'rule_id' => 'x', 'severity' => 'high', 'title' => 'Another PC', 'occurred_at' => now()->addMinute()]);
        });
        $this->travel(2)->minutes();
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk();

        $page = $this->actingAs($this->teacher)->get("/lms/exams/{$this->exam->id}/review/{$attempt->id}")->assertOk();
        $page->assertSee('unused_helper_line()')->assertSee('1 of 2 lines in the final code')->assertSee('(line 2)', false)
            ->assertSee('STUDENT-RUN-OUTPUT')->assertSee('Bulk insert')->assertSee('ChatGPT opened')
            ->assertDontSee('Before the exam')->assertDontSee('Another PC')
            ->assertSee('data-replay-data', false)->assertSee('Passed')->assertSee('5 / 10');
        $this->assertTrue(AuditLog::query()->where('action', 'lms.review.view')->where('subject_id', $attempt->id)->exists());

        // the attempt must belong to the exam in the URL
        $otherExam = Exam::factory()->code()->create();
        $this->get("/lms/exams/{$otherExam->id}/review/{$attempt->id}")->assertNotFound();
        $this->get("/lms/exams/{$this->exam->id}/results")->assertOk()->assertSee('Test Student')->assertSee('Graded');
    }

    public function test_trace_counts_only_meaningful_pasted_lines(): void
    {
        $trace = app(AttemptReview::class)->trace("  for i in range(3):\n}\n\n    total += i\nmissing_line_here\n", "x = 0\nfor i in range(3):\n    total += i\n}\n");

        $this->assertSame(['lines' => [2, 3], 'kept' => 2, 'total' => 3], $trace);
    }

    public function test_results_review_grading_and_export_are_staff_only(): void
    {
        $attempt = $this->enter();   // signed-in student, no staff login
        foreach (["/lms/exams/{$this->exam->id}/results", "/lms/exams/{$this->exam->id}/results.csv",
            "/lms/exams/{$this->exam->id}/review/{$attempt->id}"] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        $this->post("/lms/exams/{$this->exam->id}/review/{$attempt->id}/score", ['teacher_score' => 1])->assertRedirect('/login');
        $this->post("/lms/exams/{$this->exam->id}/grade")->assertRedirect('/login');
        $this->assertNull($attempt->refresh()->teacher_score);
    }
}
