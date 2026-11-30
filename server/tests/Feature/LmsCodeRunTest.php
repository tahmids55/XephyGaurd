<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Lms\Services\PistonClient;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** LMS P3: the Run button through Piston, with a faked Piston HTTP API (docs/plan/LMS_PLAN.md). */
class LmsCodeRunTest extends TestCase
{
    use RefreshDatabase;

    private const PISTON = 'http://127.0.0.1:2000/api/v2/execute';

    private Exam $exam;

    private Question $question;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['xephyguard.piston_url' => 'http://127.0.0.1:2000']);
        // without an admin every web request goes to the setup wizard
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        $this->exam = Exam::factory()->code()->open()->pin('482913')->create(['duration_min' => 30]);
        $this->question = Question::factory()->code('python')->create(['exam_id' => $this->exam->id]);
    }

    /** Fakes Piston answering every execute call with this run (and compile) stage. @param array<string, mixed> $run */
    private function piston(array $run = [], ?array $compile = null): void
    {
        Http::fake([self::PISTON => Http::response($this->pistonBody($run, $compile))]);
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>|null  $compile
     * @return array<string, mixed>
     */
    private function pistonBody(array $run = [], ?array $compile = null): array
    {
        $body = ['language' => 'python', 'version' => '3.12.0', 'run' => $run + ['stdout' => "3\n", 'stderr' => '',
            'code' => 0, 'signal' => null, 'message' => null, 'status' => null, 'cpu_time' => 12, 'wall_time' => 34]];

        return $compile === null ? $body : $body + ['compile' => $compile];
    }

    private function enter(): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $this->exam->id, 'student_number' => '2007001', 'pin' => '482913'])
            ->assertRedirect('/lms/exam');

        return Attempt::query()->whereRelation('student', 'student_number', '2007001')->sole();
    }

    private function runCode(Attempt $attempt, string $code = "print(1 + 2)\n", ?string $stdin = null, ?Question $q = null): TestResponse
    {
        return $this->postJson("/lms/attempts/{$attempt->id}/run",
            ['question_id' => ($q ?? $this->question)->id, 'code' => $code, 'stdin' => $stdin]);
    }

    public function test_a_run_passes_the_limits_to_piston_and_is_stored(): void
    {
        $this->piston();
        $attempt = $this->enter();

        $this->runCode($attempt, "    x = 1\nprint(x + 2)\n", " 1 2\n")->assertOk()->assertExactJson([
            'run_id' => Run::query()->sole()->id, 'language' => 'python', 'status' => 'ok', 'stdout' => "3\n", 'stderr' => '', 'exit_code' => 0,
            'time_ms' => 34, 'truncated' => false, 'remaining_s' => 1800,
        ]);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) {
            $body = $request->data();

            return $request->url() === self::PISTON
                && $body['language'] === 'python' && $body['version'] === '3.12.0'
                && $body['files'] === [['name' => 'main.py', 'content' => "    x = 1\nprint(x + 2)\n"]]
                && $body['stdin'] === " 1 2\n"   // not trimmed
                && $body['run_cpu_time'] === 3000 && $body['run_timeout'] === 5000
                && $body['run_memory_limit'] === 256 * 1024 * 1024
                && $body['compile_timeout'] === PistonClient::COMPILE_WALL_MS;
        });
        $run = Run::query()->sole();
        $this->assertSame([$attempt->id, $this->question->id, 'python', 'student', " 1 2\n", "3\n", 0, 34],
            [$run->attempt_id, $run->question_id, $run->language, $run->kind, $run->stdin, $run->stdout, $run->exit_code, $run->time_ms]);
        $this->assertSame(hash('sha256', "    x = 1\nprint(x + 2)\n"), $run->code_hash);
    }

    public function test_each_language_gets_its_piston_runtime_and_file_name(): void
    {
        $this->piston();
        $attempt = $this->enter();
        $expected = ['c' => ['c', 'main.c'], 'cpp' => ['c++', 'main.cpp'], 'java' => ['java', 'Main.java']];
        foreach ($expected as $language => [$runtime, $file]) {
            $q = Question::factory()->code($language)->create(['exam_id' => $this->exam->id]);
            $this->runCode($attempt, 'int main(){}', null, $q)->assertOk();
            Http::assertSent(fn (HttpRequest $r) => $r->data()['language'] === $runtime && $r->data()['files'][0]['name'] === $file);
            $this->travel(3)->seconds();
        }
        $this->assertSame(['c', 'cpp', 'java'], Run::query()->orderBy('id')->pluck('language')->all());
    }

    public function test_output_is_cut_to_64_kb_per_stream(): void
    {
        $this->piston(['stdout' => str_repeat('a', 70_000), 'stderr' => str_repeat('é', 40_000), 'status' => 'OL',
            'message' => 'stdout length exceeded', 'code' => null, 'signal' => 'SIGKILL']);
        $attempt = $this->enter();

        $json = $this->runCode($attempt)->assertOk()->json();
        $this->assertSame(['output_limit', true, null], [$json['status'], $json['truncated'], $json['exit_code']]);
        $this->assertSame(PistonClient::OUTPUT_MAX_BYTES, strlen($json['stdout']));
        $this->assertLessThanOrEqual(PistonClient::OUTPUT_MAX_BYTES, strlen($json['stderr']));
        $this->assertTrue(mb_check_encoding($json['stderr'], 'UTF-8'));
        $this->assertSame(PistonClient::OUTPUT_MAX_BYTES, strlen(Run::query()->sole()->stdout));
    }

    public function test_a_compile_error_shows_the_compiler_output_and_a_timeout_says_so(): void
    {
        Http::fake([self::PISTON => Http::sequence()
            ->push($this->pistonBody([], ['stdout' => '', 'stderr' => "main.c:1: error: expected ';'\n", 'code' => 1, 'signal' => null]))
            ->push($this->pistonBody(['stdout' => '', 'code' => null, 'signal' => 'SIGKILL', 'status' => 'TO',
                'message' => 'Time limit exceeded']))]);
        $attempt = $this->enter();
        $this->runCode($attempt)->assertOk()->assertJson(['status' => 'compile_error', 'exit_code' => 1,
            'stderr' => "main.c:1: error: expected ';'\n"]);

        $this->travel(3)->seconds();
        $this->runCode($attempt, "while True: pass\n")->assertOk()
            ->assertJson(['status' => 'time_limit', 'exit_code' => null, 'stderr' => 'Time limit exceeded']);
        $this->assertSame(2, Run::query()->count());
    }

    public function test_one_run_per_3_seconds_per_attempt(): void
    {
        $this->piston();
        $attempt = $this->enter();

        $this->runCode($attempt)->assertOk();
        $this->runCode($attempt)->assertStatus(429)->assertHeader('Retry-After', '3')->assertJson(['retry_after' => 3]);
        $this->travel(2)->seconds();
        $this->runCode($attempt)->assertStatus(429);
        $this->travel(1)->seconds();
        $this->runCode($attempt)->assertOk();

        Http::assertSentCount(2);
        $this->assertSame(2, Run::query()->count());
    }

    public function test_a_locked_attempt_is_refused_and_nothing_runs(): void
    {
        $this->piston();
        $attempt = $this->enter();
        $attempt->update(['locked' => true]);

        $this->runCode($attempt)->assertStatus(423);
        Http::assertNothingSent();
        $this->assertSame(0, Run::query()->count());

        // the refusal does not use up the student's next run
        $attempt->update(['locked' => false]);
        $this->runCode($attempt)->assertOk();
    }

    public function test_runs_are_refused_from_the_deadline_on_and_after_submission(): void
    {
        $this->piston();
        $attempt = $this->enter();

        $this->travel(30)->minutes();
        $this->runCode($attempt)->assertStatus(409);
        $this->assertNotNull($attempt->refresh()->submitted_at);   // graded right away, as for answers

        $other = Question::factory()->code()->create(['exam_id' => $this->exam->id]);
        $this->runCode($attempt, 'print(1)', null, $other)->assertStatus(409);
        Http::assertNothingSent();
        $this->assertSame(0, Run::query()->count());
    }

    public function test_a_full_run_queue_answers_busy_and_stores_nothing(): void
    {
        config(['xephyguard.piston_wait_s' => 0]);
        $this->piston();
        $attempt = $this->enter();
        $held = [];
        for ($i = 0; $i < 8; $i++) {
            $held[$i] = Cache::lock("lms-piston-slot:{$i}", 60);
            $this->assertTrue($held[$i]->get());
        }

        $this->runCode($attempt)->assertStatus(503)->assertHeader('Retry-After', '5');
        Http::assertNothingSent();
        $this->assertSame(0, Run::query()->count());

        // one slot free again: the next run goes through (after the 3 s interval)
        $held[5]->release();
        $this->travel(3)->seconds();
        $this->runCode($attempt)->assertOk();
        $this->assertTrue(Cache::lock('lms-piston-slot:5', 60)->get(), 'the slot is released after the run');
    }

    public function test_an_unreachable_runner_is_reported_and_the_run_recorded(): void
    {
        Http::fake([self::PISTON => fn () => throw new ConnectionException('Connection refused')]);
        $attempt = $this->enter();

        $this->runCode($attempt)->assertStatus(503)->assertJsonStructure(['message', 'run_id']);
        $run = Run::query()->sole();
        $this->assertNull($run->exit_code);
        $this->assertStringContainsString('did not run', (string) $run->stderr);
        $this->assertStringNotContainsString('Connection refused', (string) $run->stderr);
    }

    public function test_only_the_attempts_own_code_questions_and_url_are_accepted(): void
    {
        $this->piston();
        $attempt = $this->enter();
        $mcq = Question::factory()->create(['exam_id' => $this->exam->id]);
        $foreign = Question::factory()->code()->create();
        $stranger = Attempt::factory()->create(['exam_id' => $this->exam->id]);

        $this->runCode($attempt, 'print(1)', null, $mcq)->assertStatus(422)->assertJsonValidationErrors('question_id');
        $this->runCode($attempt, 'print(1)', null, $foreign)->assertStatus(422)->assertJsonValidationErrors('question_id');
        $this->runCode($attempt, '   ')->assertStatus(422)->assertJsonValidationErrors('code');
        $this->runCode($stranger)->assertStatus(403);
        Http::assertNothingSent();

        $this->post('/lms/logout');
        $this->runCode($attempt)->assertStatus(401);
        $this->assertSame(0, Run::query()->count());
    }
}
