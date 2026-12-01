<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Question;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** LMS open sign-in: anyone with the PIN types a roll number; no roster needed; one PC per roll. */
class LmsOpenSignInTest extends TestCase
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

    private function exam(string $signIn = 'open'): Exam
    {
        $exam = Exam::factory()->open()->pin('482913')->create(['sign_in' => $signIn, 'duration_min' => 30]);
        $question = Question::factory()->create(['exam_id' => $exam->id]);
        Option::factory()->correct()->create(['question_id' => $question->id]);
        Option::factory()->create(['question_id' => $question->id]);

        return $exam;
    }

    private function enter(Exam $exam, string $roll, string $ip = '192.168.10.21', string $pin = '482913'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->from('/lms/login')
            ->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => $roll, 'pin' => $pin]);
    }

    public function test_any_typed_roll_enters_an_open_exam_and_is_linked_only_when_on_the_roster(): void
    {
        $exam = $this->exam();
        $onRoster = Student::create(['student_number' => '2007001', 'name' => 'Rafi Ahmed', 'login' => 's2007001']);

        $this->get('/lms/login')->assertSee($exam->title)->assertDontSee('roster students only');
        $this->enter($exam, '  cse  21-07 ')->assertRedirect('/lms/exam');
        $guest = Attempt::query()->sole();
        $this->assertSame(['CSE 21-07', null, '192.168.10.21'], [$guest->roll, $guest->student_id, $guest->entry_ip]);
        $this->assertSame($guest->id, session('lms.attempt_id'));
        $this->get('/lms/exam')->assertOk()->assertSee('Roll CSE 21-07');
        $this->assertSame('CSE 21-07', AuditLog::query()->where('action', 'lms.login')->sole()->details['roll']);

        $this->post('/lms/logout');
        $this->enter($exam, '2007001', '192.168.10.22')->assertRedirect('/lms/exam');
        $linked = Attempt::query()->where('roll', '2007001')->sole();
        $this->assertSame($onRoster->id, $linked->student_id);
        $this->get('/lms/exam')->assertSee('Rafi Ahmed · 2007001');
        $this->assertSame(1, Student::count(), 'nothing is added to the roster');
    }

    public function test_wrong_pin_and_odd_characters_are_refused(): void
    {
        $exam = $this->exam();

        $this->enter($exam, '2007001', pin: '000000')->assertSessionHasErrors(['pin' => 'The PIN is wrong.']);
        $this->enter($exam, '<b>me</b>')->assertSessionHasErrors('student_number');
        $this->assertSame(0, Attempt::count());
    }

    public function test_a_roll_re_enters_only_from_its_own_pc_until_the_teacher_moves_it(): void
    {
        $exam = $this->exam();
        $this->enter($exam, 'A-17', '192.168.10.21')->assertRedirect('/lms/exam');
        $attempt = Attempt::query()->sole();

        // a classmate (or a second PC) typing the same roll is refused and audited
        $this->post('/lms/logout');
        $this->enter($exam, 'a-17', '192.168.10.30')
            ->assertSessionHasErrors(['student_number' => 'This roll number is already writing this exam on another PC. Ask your teacher.']);
        $this->assertNull(session('lms.attempt_id'));
        $this->assertSame(1, AuditLog::query()->where('action', 'lms.login.refused')->count());

        // the same PC gets back in (a reload, a closed tab)
        $this->enter($exam, 'A-17', '192.168.10.21')->assertRedirect('/lms/exam');
        $this->assertSame($attempt->id, session('lms.attempt_id'));
        $oldPc = session()->all();

        // the teacher frees it; the new PC takes it over, the old PC's session ends
        $this->post('/lms/logout');
        $this->actingAs($this->teacher)->getJson("/lms/exams/{$exam->id}/live.json")
            ->assertJsonPath('attempts.0.movable', true)->assertJsonPath('attempts.0.student_number', 'A-17');
        $this->postJson("/lms/exams/{$exam->id}/move", ['attempt_id' => $attempt->id])->assertOk()->assertJsonPath('changed', 1);
        $this->assertNull($attempt->refresh()->entry_ip);
        $this->assertSame(1, AuditLog::query()->where('action', 'lms.attempt.move')->count());
        $this->app['auth']->forgetGuards();

        $this->enter($exam, 'A-17', '192.168.10.30')->assertRedirect('/lms/exam');
        $this->assertSame('192.168.10.30', $attempt->refresh()->entry_ip);
        $this->assertSame(1, Attempt::count(), 'the work stays in one attempt');

        $this->withSession($oldPc)->withServerVariables(['REMOTE_ADDR' => '192.168.10.21'])
            ->getJson("/lms/attempts/{$attempt->id}/state")->assertStatus(401);
    }

    public function test_move_is_only_for_open_exams_and_one_attempt(): void
    {
        $roster = $this->exam('roster');
        $attempt = Attempt::factory()->create(['exam_id' => $roster->id, 'entry_ip' => '192.168.10.21']);
        $this->actingAs($this->teacher);

        $this->postJson("/lms/exams/{$roster->id}/move", ['attempt_id' => $attempt->id])->assertOk()->assertJsonPath('changed', 0);
        $this->assertSame('192.168.10.21', $attempt->refresh()->entry_ip);
        $this->postJson("/lms/exams/{$roster->id}/move", [])->assertUnprocessable();
    }

    public function test_roster_exams_still_need_a_roster_number_and_ignore_the_pc(): void
    {
        $exam = $this->exam('roster');
        Student::create(['student_number' => '2007001', 'name' => 'Rafi Ahmed', 'login' => 's2007001']);

        $this->get('/lms/login')->assertSee($exam->title.' (roster students only)');
        $this->enter($exam, 'CSE-1')->assertSessionHasErrors(['pin' => 'The student number or PIN is wrong.']);
        $this->enter($exam, '2007001', '192.168.10.21')->assertRedirect('/lms/exam');
        $this->post('/lms/logout');
        $this->enter($exam, '2007001', '192.168.10.30')->assertRedirect('/lms/exam');
        $this->assertSame(1, Attempt::count());
    }

    public function test_who_can_sign_in_is_set_per_exam_and_frozen_after_the_first_entry(): void
    {
        $this->actingAs($this->teacher);
        $this->get('/lms/exams')->assertSee('Anyone with the PIN (types a roll number)');
        $this->post('/lms/exams', ['title' => 'Quiz', 'type' => 'mcq', 'duration_min' => 30, 'paste_policy' => 'allow_log',
            'negative_mark' => '0', 'pin' => '482913', 'sign_in' => 'open'])->assertSessionHasNoErrors();
        $exam = Exam::query()->sole();
        $this->assertTrue($exam->isOpenSignIn());

        Attempt::factory()->create(['exam_id' => $exam->id]);
        $this->put("/lms/exams/{$exam->id}", ['title' => 'Quiz', 'duration_min' => 30, 'paste_policy' => 'allow_log',
            'status' => 'draft', 'sign_in' => 'roster'])->assertSessionHasErrors('sign_in');
        $this->assertTrue($exam->refresh()->isOpenSignIn());
    }

    public function test_the_student_channel_is_signed_for_the_sessions_attempt_without_an_account(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret']);
        $exam = $this->exam();
        $this->enter($exam, 'A-17')->assertRedirect('/lms/exam');
        $attempt = Attempt::query()->sole();
        $channel = 'private-lms.attempt.'.$attempt->id;

        $this->postJson('/lms/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])
            ->assertOk()->assertExactJson(['auth' => 'test-key:'.hash_hmac('sha256', '1234.5678:'.$channel, 'test-secret')]);
        $this->postJson('/lms/broadcasting/auth', ['socket_id' => 'x', 'channel_name' => $channel])->assertUnprocessable();
    }

    public function test_results_and_csv_show_the_roll(): void
    {
        $exam = $this->exam();
        $this->enter($exam, 'CSE-9')->assertRedirect('/lms/exam');
        $this->post('/lms/logout');
        $this->actingAs($this->teacher);

        $this->get("/lms/exams/{$exam->id}/results")->assertOk()->assertSee('CSE-9');
        $this->assertStringContainsString("\nCSE-9,", $this->get("/lms/exams/{$exam->id}/results.csv")->streamedContent());
    }
}
