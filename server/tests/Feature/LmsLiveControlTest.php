<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Events\AttemptChanged;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** LMS P5: the teacher's live control (lock, extend, force submit), the live grid and the Reverb channels. */
class LmsLiveControlTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['xephyguard.piston_url' => 'http://127.0.0.1:2000']);
        // without an admin every web request goes to the setup wizard
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        $this->teacher = User::create(['name' => 'Tess Teacher', 'email' => 'tess@lab.test', 'password' => 'correct-horse-battery',
            'role' => 'assistant']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        Student::create(['student_number' => '2007002', 'name' => 'Other Student', 'login' => 's2007002']);
    }

    private function mcqExam(): Exam
    {
        $exam = Exam::factory()->open()->pin('482913')->create(['duration_min' => 30]);
        $question = Question::factory()->create(['exam_id' => $exam->id, 'type' => 'mcq', 'points' => 2]);
        Option::factory()->create(['question_id' => $question->id, 'body' => '4', 'is_correct' => true]);
        Option::factory()->create(['question_id' => $question->id, 'body' => '5', 'is_correct' => false]);

        return $exam;
    }

    private function codeExam(): Exam
    {
        $exam = Exam::factory()->code()->open()->pin('482913')->create(['duration_min' => 30]);
        Question::factory()->code('python')->create(['exam_id' => $exam->id, 'starter_code' => '']);

        return $exam;
    }

    /** Signs the student in (the test's session now holds this attempt) and returns the attempt. */
    private function enter(Exam $exam, string $number = '2007001'): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => $number, 'pin' => '482913'])
            ->assertRedirect('/lms/exam');

        return Attempt::query()->where('exam_id', $exam->id)->whereRelation('student', 'student_number', $number)->sole();
    }

    /** A second student's attempt, created directly so the session stays with the first one. */
    private function otherAttempt(Exam $exam): Attempt
    {
        return Attempt::enter($exam, '2007002', Student::query()->where('student_number', '2007002')->sole(), null, '192.168.10.99');
    }

    private function mcqAnswer(Attempt $attempt, Exam $exam)
    {
        $question = $exam->questions()->first();

        return $this->postJson("/lms/attempts/{$attempt->id}/answers",
            ['question_id' => $question->id, 'option_id' => $question->options()->where('is_correct', true)->value('id')]);
    }

    /** One empty-editor tick: nothing typed, the document stays ''. */
    private function idleTick(int $seq): array
    {
        $empty = hash('sha256', '');

        return ['seq' => $seq, 't' => 1_780_000_000_000 + $seq * 1000, 'ops' => [], 'keys' => 0, 'backspaces' => 0,
            'idle_ms' => 1000, 'focus' => true, 'cursor' => 0, 'doc_len' => 0, 'doc_hash' => $empty, 'prev_hash' => $empty];
    }

    // ---- the lock is enforced by the server ----

    public function test_a_locked_attempt_refuses_answers_events_runs_and_the_students_submit(): void
    {
        Http::fake();
        $mcq = $this->mcqExam();
        $attempt = $this->enter($mcq);
        $this->actingAs($this->teacher)->postJson("/lms/exams/{$mcq->id}/lock", ['attempt_id' => $attempt->id, 'locked' => true])
            ->assertOk()->assertJson(['changed' => 1]);

        $this->mcqAnswer($attempt, $mcq)->assertStatus(423);
        $this->assertSame(0, $attempt->answers()->count());
        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertStatus(423);
        $this->assertNull($attempt->refresh()->submitted_at);

        $code = $this->codeExam();
        $coded = $this->enter($code);
        $question = $code->questions()->first();
        $coded->update(['locked' => true]);
        $this->postJson("/lms/attempts/{$coded->id}/events", ['question_id' => $question->id, 'doc' => '',
            'ticks' => [$this->idleTick(1)], 'pastes' => []])->assertStatus(423);
        $this->assertSame(0, AttemptEvent::query()->count());
        $this->postJson("/lms/attempts/{$coded->id}/run", ['question_id' => $question->id, 'code' => "print(1)\n", 'stdin' => null])
            ->assertStatus(423);
        Http::assertNothingSent();

        // unlocked: the same requests go through
        $this->actingAs($this->teacher)->postJson("/lms/exams/{$code->id}/lock", ['locked' => false])->assertJson(['changed' => 1]);
        $this->postJson("/lms/attempts/{$coded->id}/events", ['question_id' => $question->id, 'doc' => '',
            'ticks' => [$this->idleTick(1)], 'pastes' => []])->assertOk()->assertJson(['acked_seq' => 1]);
    }

    public function test_the_deadline_still_submits_a_locked_attempt(): void
    {
        $exam = $this->mcqExam();
        $attempt = $this->enter($exam);
        $attempt->update(['locked' => true]);
        $this->travel(31)->minutes();

        $this->postJson("/lms/attempts/{$attempt->id}/submit")->assertOk();
        $this->assertNotNull($attempt->refresh()->submitted_at);
        $this->assertTrue(AuditLog::query()->where('action', 'lms.submit')->where('details->by', 'deadline')->exists());
    }

    // ---- teacher controls ----

    public function test_lock_and_unlock_one_or_all_students_are_audited_and_pushed(): void
    {
        Event::fake([AttemptChanged::class]);
        $exam = $this->mcqExam();
        $mine = $this->enter($exam);
        $other = $this->otherAttempt($exam);
        $done = $this->otherAttempt($this->mcqExam());   // another exam: never touched
        $this->actingAs($this->teacher);

        $this->postJson("/lms/exams/{$exam->id}/lock", ['attempt_id' => $other->id, 'locked' => true])->assertJson(['changed' => 1]);
        $this->assertSame([false, true], [$mine->refresh()->locked, $other->refresh()->locked]);
        Event::assertDispatched(AttemptChanged::class, fn (AttemptChanged $e) => $e->attemptId === $other->id
            && $e->payload['locked'] === true && $e->broadcastOn()[0]->name === 'private-lms.attempt.'.$other->id
            && $e->broadcastOn()[1]->name === 'private-lms.exam.'.$exam->id);

        // all: only the attempts that change are counted and pushed
        $this->postJson("/lms/exams/{$exam->id}/lock", ['locked' => true])->assertJson(['changed' => 1]);
        $this->assertTrue($mine->refresh()->locked);
        $this->assertFalse($done->refresh()->locked);
        $this->postJson("/lms/exams/{$exam->id}/lock", ['locked' => false])->assertJson(['changed' => 2]);
        $this->assertFalse($mine->refresh()->locked || $other->refresh()->locked);
        Event::assertDispatchedTimes(AttemptChanged::class, 4);

        $log = AuditLog::query()->where('action', 'lms.attempt.lock')->where('subject_id', $other->id)->sole();
        $this->assertSame($this->teacher->id, $log->user_id);
        $this->assertSame(2, AuditLog::query()->where('action', 'lms.attempt.unlock')->count());

        // an attempt of another exam is refused, not silently ignored
        $this->postJson("/lms/exams/{$exam->id}/lock", ['attempt_id' => $done->id, 'locked' => true])
            ->assertStatus(422)->assertJsonValidationErrors('attempt_id');
    }

    public function test_extend_moves_the_deadline_and_reopens_an_attempt_not_yet_submitted(): void
    {
        $exam = $this->mcqExam();
        $attempt = $this->enter($exam);
        $deadline = $attempt->deadline_at->copy();
        $this->travel(31)->minutes();   // over, but the scheduler has not submitted it yet

        $this->actingAs($this->teacher)->postJson("/lms/exams/{$exam->id}/extend", ['attempt_id' => $attempt->id, 'minutes' => 10])
            ->assertOk()->assertJson(['changed' => 1]);
        $this->assertTrue($attempt->refresh()->deadline_at->equalTo($deadline->copy()->addMinutes(10)));
        $this->mcqAnswer($attempt, $exam)->assertOk();
        $this->getJson("/lms/attempts/{$attempt->id}/state")->assertOk()
            ->assertJson(['attempt_id' => $attempt->id, 'locked' => false, 'submitted' => false, 'remaining_s' => 540]);

        $log = AuditLog::query()->where('action', 'lms.attempt.extend')->sole();
        $this->assertSame(['scope' => 'one', 'minutes' => 10], array_intersect_key($log->details, ['scope' => 1, 'minutes' => 1]));

        $this->postJson("/lms/exams/{$exam->id}/extend", ['minutes' => 0])->assertStatus(422);
        $this->postJson("/lms/exams/{$exam->id}/extend", ['minutes' => 241])->assertStatus(422);
    }

    public function test_extend_all_makes_the_whole_exam_longer_at_any_time(): void
    {
        $this->freezeSecond();
        $exam = $this->mcqExam();   // started a minute ago, 30 min
        $attempt = $this->enter($exam);
        $deadline = $attempt->deadline_at->copy();
        $end = $exam->endsAt()->copy();
        $this->travel(31)->minutes();   // the exam's time is over
        $this->assertTrue($exam->refresh()->hasEnded());

        // the exam page posts a plain form and goes back with a message
        $this->actingAs($this->teacher)->from("/lms/exams/{$exam->id}")
            ->post("/lms/exams/{$exam->id}/extend", ['minutes' => 15])
            ->assertRedirect("/lms/exams/{$exam->id}")
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Exam extended by 15 min') && str_contains($s, '1 student'));

        $exam->refresh();
        $this->assertSame(45, $exam->duration_min);
        $this->assertTrue($exam->endsAt()->equalTo($end->copy()->addMinutes(15)));
        $this->assertFalse($exam->hasEnded(), 'new students may sign in again');
        $this->assertTrue($attempt->refresh()->deadline_at->equalTo($deadline->copy()->addMinutes(15)));
        $log = AuditLog::query()->where('action', 'lms.exam.extend')->sole();
        $this->assertSame(['minutes' => 15, 'duration_from' => 30, 'duration_to' => 45],
            array_intersect_key($log->details, ['minutes' => 1, 'duration_from' => 1, 'duration_to' => 1]));

        // live view "Extend all" (JSON) does the same; the exam never goes past the longest duration
        $this->postJson("/lms/exams/{$exam->id}/extend", ['minutes' => 5])->assertOk()->assertJson(['changed' => 1]);
        $this->assertSame(50, $exam->refresh()->duration_min);
        $exam->update(['duration_min' => Exam::MAX_DURATION_MIN - 2]);
        $this->postJson("/lms/exams/{$exam->id}/extend", ['minutes' => 5])->assertStatus(422)->assertJsonValidationErrors('minutes');
        $this->assertSame(Exam::MAX_DURATION_MIN - 2, $exam->refresh()->duration_min);
    }

    public function test_the_exam_page_offers_extend_time_only_while_open(): void
    {
        $exam = $this->mcqExam();
        $this->actingAs($this->teacher)->get("/lms/exams/{$exam->id}")->assertOk()->assertSee('Extend time');
        $exam->update(['status' => 'closed']);
        $this->get("/lms/exams/{$exam->id}")->assertOk()->assertDontSee('Extend time');
    }

    public function test_force_submit_grades_and_skips_submitted_students(): void
    {
        $exam = $this->mcqExam();
        $attempt = $this->enter($exam);
        $this->mcqAnswer($attempt, $exam)->assertOk();
        $other = $this->otherAttempt($exam);
        $other->update(['locked' => true]);   // a lock does not stop the teacher's submit

        $this->actingAs($this->teacher)->postJson("/lms/exams/{$exam->id}/force-submit", ['attempt_id' => $attempt->id])
            ->assertJson(['changed' => 1]);
        $this->assertSame(2.0, $attempt->refresh()->score);
        $this->postJson("/lms/exams/{$exam->id}/force-submit")->assertJson(['changed' => 1]);
        $this->assertNotNull($other->refresh()->submitted_at);
        $this->assertSame(2, AuditLog::query()->where('action', 'lms.submit')->where('details->by', 'teacher')->count());

        // submitted attempts are left alone by every control
        $this->postJson("/lms/exams/{$exam->id}/lock", ['locked' => true])->assertJson(['changed' => 0]);
        $this->postJson("/lms/exams/{$exam->id}/extend", ['minutes' => 5])->assertJson(['changed' => 0]);
        $this->assertFalse($attempt->refresh()->locked);

        // the student's page learns it on its next poll (and reloads to the submitted page)
        $this->getJson("/lms/attempts/{$attempt->id}/state")->assertOk()->assertJson(['submitted' => true, 'locked' => false]);
    }

    // ---- live grid ----

    public function test_the_live_grid_shows_activity_pastes_flags_and_state(): void
    {
        $exam = $this->codeExam();
        $attempt = $this->enter($exam);
        $question = $exam->questions()->first();
        AttemptEvent::factory()->create(['attempt_id' => $attempt->id, 'question_id' => $question->id, 'paste_count' => 2,
            'flag_count' => 1, 'flags' => [['type' => 'seq_gap', 'seq' => 4]], 'received_at' => now()->subSeconds(20)]);
        AttemptEvent::factory()->create(['attempt_id' => $attempt->id, 'question_id' => $question->id, 'seq_from' => 6,
            'seq_to' => 9, 'paste_count' => 1, 'received_at' => now()->subSeconds(5)]);
        $attempt->update(['locked' => true]);

        $json = $this->actingAs($this->teacher)->getJson("/lms/exams/{$exam->id}/live.json")->assertOk()->json();
        $this->assertCount(1, $json['attempts']);
        $row = $json['attempts'][0];
        $this->assertSame(['Test Student', '2007001', true, false, 3, 1, ['seq_gap' => 1]],
            [$row['student'], $row['student_number'], $row['locked'], $row['submitted'], $row['pastes'], $row['flags'], $row['flag_kinds']]);
        $this->assertSame(now()->subSeconds(5)->toIso8601String(), $row['last_seen_at']);
        $this->assertSame(1800, $row['remaining_s']);

        $this->get("/lms/exams/{$exam->id}/live")->assertOk()->assertSee('data-live-channel="lms.exam.'.$exam->id.'"', false)
            ->assertSee('Lock all');
    }

    public function test_the_live_grid_and_controls_are_staff_only(): void
    {
        $exam = $this->mcqExam();
        $attempt = $this->enter($exam);   // a signed-in student is not staff

        $this->get("/lms/exams/{$exam->id}/live")->assertRedirect('/login');
        $this->getJson("/lms/exams/{$exam->id}/live.json")->assertStatus(401);
        $this->postJson("/lms/exams/{$exam->id}/lock", ['locked' => true])->assertStatus(401);
        $this->postJson("/lms/exams/{$exam->id}/force-submit")->assertStatus(401);
        $this->assertFalse($attempt->refresh()->locked);
        $this->assertNull($attempt->submitted_at);
    }

    // ---- Reverb channel sign-in ----

    /** Signs channels with a real Pusher-protocol broadcaster (tests default to the null one, which signs anything). */
    private function reverb(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1']);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');   // channels are registered on the default broadcaster
    }

    public function test_a_student_can_join_only_their_own_attempt_channel(): void
    {
        $this->reverb();
        $exam = $this->mcqExam();
        $attempt = $this->enter($exam);
        $other = $this->otherAttempt($exam);

        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.attempt.'.$attempt->id])
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.attempt.'.$other->id])
            ->assertForbidden();
        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.exam.'.$exam->id])
            ->assertForbidden();
        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lab.1'])
            ->assertForbidden();
        // the staff endpoint needs a staff login
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.attempt.'.$attempt->id])
            ->assertStatus(401);
    }

    public function test_the_exam_channel_is_for_staff_and_the_attempt_channel_never_is(): void
    {
        $this->reverb();
        $exam = $this->mcqExam();
        $attempt = $this->otherAttempt($exam);
        $this->actingAs($this->teacher);

        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.exam.'.$exam->id])
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.attempt.'.$attempt->id])
            ->assertForbidden();
        // without a student session the student endpoint is closed to staff too
        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.attempt.'.$attempt->id])
            ->assertStatus(401);

        $this->teacher->update(['active' => false]);
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lms.exam.'.$exam->id])
            ->assertForbidden();
    }
}
