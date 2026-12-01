<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Exam;
use App\Lms\Models\Option;
use App\Lms\Models\Run;
use App\Models\AuditLog;
use App\Models\Lab;
use App\Models\Pc;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** LMS P1: student PIN login and the one-attempt-per-student rule (docs/plan/LMS_PLAN.md). */
class LmsStudentLoginTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        // without an admin every web request goes to the setup wizard
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        $this->student = Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
    }

    private function exam(string $status = 'open'): Exam
    {
        return Exam::factory()->pin('482913')->create(['status' => $status, 'duration_min' => 45]);
    }

    private function enter(Exam $exam, string $pin = '482913', string $number = '2007001'): TestResponse
    {
        return $this->from('/lms/login')->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => $number, 'pin' => $pin]);
    }

    public function test_login_creates_the_attempt_with_a_server_deadline_and_the_pc(): void
    {
        $this->freezeSecond();
        $lab = Lab::create(['name' => 'Lab']);
        $pc = Pc::create(['lab_id' => $lab->id, 'name' => 'PC-01', 'hostname' => 'pc-01', 'ip' => '192.168.10.21']);
        $exam = $this->exam();

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.21'])
            ->from('/lms/login')->post('/lms/login', ['exam_id' => $exam->id, 'student_number' => '2007001', 'pin' => '482913',
                'deadline_at' => '2099-01-01 00:00:00'])   // ignored: only the server sets it
            ->assertRedirect('/lms/exam');

        $this->assertGuest('web');
        $attempt = Attempt::query()->sole();
        $this->assertSame($attempt->id, session('lms.attempt_id'));   // the session holds this one attempt
        $this->assertSame('2007001', $attempt->roll);
        $this->assertSame([$exam->id, $this->student->id, $pc->id], [$attempt->exam_id, $attempt->student_id, $attempt->pc_id]);
        $this->assertTrue($attempt->started_at->equalTo(now()));
        $this->assertTrue($attempt->deadline_at->equalTo(now()->addMinutes(45)));
        $this->assertNull(AuditLog::query()->where('action', 'lms.login')->sole()->user_id);
        $this->get('/lms/exam')->assertOk()->assertSee($exam->title)->assertSee('2007001');
    }

    public function test_wrong_pin_or_unknown_number_is_refused(): void
    {
        $exam = $this->exam();

        $this->enter($exam, '000000')->assertRedirect('/lms/login')->assertSessionHasErrors('pin');
        $this->enter($exam, '482913', '9999999')->assertSessionHasErrors('pin');

        $this->assertNull(session('lms.attempt_id'));
        $this->assertSame(0, Attempt::count());
        $this->get('/lms/exam')->assertRedirect('/lms/login');
    }

    public function test_a_pin_only_opens_its_own_exam(): void
    {
        $this->exam();
        $other = Exam::factory()->open()->pin('111111')->create();

        $this->enter($other, '482913')->assertSessionHasErrors('pin');

        $this->assertSame(0, Attempt::count());
    }

    public function test_closed_draft_and_not_yet_started_exams_are_refused(): void
    {
        $future = Exam::factory()->open()->pin('482913')->create(['starts_at' => now()->addHour()]);

        foreach ([$this->exam('closed'), $this->exam('draft'), $future] as $exam) {
            $this->enter($exam)->assertSessionHasErrors('exam_id');
        }

        $this->assertNull(session('lms.attempt_id'));
        $this->assertSame(0, Attempt::count());
    }

    public function test_closing_the_exam_shuts_out_a_signed_in_student(): void
    {
        $exam = $this->exam();
        $this->enter($exam)->assertRedirect('/lms/exam');

        $exam->update(['status' => 'closed']);

        $this->get('/lms/exam')->assertRedirect('/lms/login')->assertSessionHasErrors('exam_id');
        $this->getJson('/lms/exam')->assertUnauthorized();
    }

    public function test_one_attempt_per_student(): void
    {
        $this->freezeSecond();
        $exam = $this->exam();
        $this->enter($exam)->assertRedirect('/lms/exam');
        $first = Attempt::query()->sole();
        $this->post('/lms/logout')->assertRedirect('/lms/login');
        $this->assertNull(session('lms.attempt_id'));

        $this->travel(20)->minutes();
        $this->enter($exam)->assertRedirect('/lms/exam');

        $again = Attempt::query()->sole();
        $this->assertSame($first->id, $again->id);
        $this->assertTrue($again->deadline_at->equalTo($first->deadline_at), 're-entry must not move the deadline');

        $this->expectException(UniqueConstraintViolationException::class);
        Attempt::factory()->create(['exam_id' => $exam->id, 'student_id' => $this->student->id]);
    }

    public function test_login_is_throttled_per_pc_even_with_changing_student_numbers(): void
    {
        $exam = $this->exam();
        for ($i = 0; $i < 5; $i++) {
            $this->enter($exam, '000000', "guess$i")->assertSessionHasErrors('pin');
        }

        $this->enter($exam)->assertSessionHasErrors('pin');   // the right PIN is refused too
        $this->assertStringContainsString('Too many attempts', session('errors')->first('pin'));
        $this->assertSame(0, Attempt::count());

        $this->travel(301)->seconds();
        $this->enter($exam)->assertRedirect('/lms/exam');
    }

    public function test_a_student_session_does_not_open_staff_pages(): void
    {
        $this->enter($this->exam())->assertRedirect('/lms/exam');

        $this->get('/')->assertRedirect('/login');
        $this->get('/roster')->assertRedirect('/login');
    }

    public function test_login_page_lists_only_open_exams(): void
    {
        $open = Exam::factory()->open()->create(['title' => 'Open exam']);
        Exam::factory()->closed()->create(['title' => 'Closed exam']);

        $this->get('/lms/login')->assertOk()->assertSee($open->title)->assertDontSee('Closed exam');
    }

    public function test_factories_build_every_table_and_deleting_the_exam_removes_it_all(): void
    {
        $option = Option::factory()->correct()->create();
        $case = CodeTestCase::factory()->create();
        Answer::factory()->create();
        AttemptEvent::factory()->create();
        Run::factory()->create();
        $this->assertArrayNotHasKey('is_correct', $option->toArray());
        $this->assertArrayNotHasKey('pin_hash', $case->question->exam->toArray());

        Exam::query()->get()->each->delete();

        $this->assertSame([0, 0, 0, 0, 0, 0], [Option::count(), CodeTestCase::count(), Attempt::count(), Answer::count(),
            AttemptEvent::count(), Run::count()]);
    }

    public function test_the_sign_in_page_and_the_public_notice_say_what_the_exam_editor_records(): void
    {
        Setting::set('retention_days_raw', 90);
        Setting::set('retention_days_reports', 1000);
        $this->exam();

        // before entering: the full notice, with this lab's retention periods (ETHICS "LMS exams")
        foreach (['/lms/login', '/notice'] as $page) {
            $this->get($page)->assertOk()
                ->assertSee('Exams: what the exam editor records')
                ->assertSee('recorded with its full text, also when the exam blocks pasting')
                ->assertSee('Only the exam editor is recorded')
                ->assertSee('deleted after 90 days')
                ->assertSee('kept for 1000 days');
        }
        // the public notice no longer claims that nothing typed or pasted is ever kept
        $this->get('/notice')->assertDontSee('The keys you press are never recorded.</span>', false)
            ->assertSee('except what you write in the exam editor');
    }
}
