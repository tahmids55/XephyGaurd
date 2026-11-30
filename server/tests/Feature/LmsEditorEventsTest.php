<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** LMS P4: code editor ticks, the server replay and paste capture (docs/plan/LMS_PLAN.md). */
class LmsEditorEventsTest extends TestCase
{
    use RefreshDatabase;

    private Exam $exam;

    private Question $question;

    /** The browser's copy of the document while a test builds ticks. */
    private string $doc = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        User::create(['name' => 'Owner', 'email' => 'owner@lab.test', 'password' => 'correct-horse-battery', 'role' => 'admin']);
        Student::create(['student_number' => '2007001', 'name' => 'Test Student', 'login' => 's2007001']);
        $this->exam = Exam::factory()->code()->open()->pin('482913')->create(['duration_min' => 30]);
        $this->question = Question::factory()->code('python')->create(['exam_id' => $this->exam->id,
            'starter_code' => "def main():\r\n    pass\r\n"]);
    }

    private function enter(): Attempt
    {
        $this->post('/lms/login', ['exam_id' => $this->exam->id, 'student_number' => '2007001', 'pin' => '482913'])
            ->assertRedirect('/lms/exam');
        $this->doc = "def main():\n    pass\n";    // the starter code as CodeMirror holds it

        return Attempt::query()->whereRelation('student', 'student_number', '2007001')->sole();
    }

    /**
     * One tick as the editor builds it: applies the ops (UTF-16 positions) to $this->doc and hashes before and after.
     *
     * @param  list<array{0: int, 1: int, 2: string, 3?: string}>  $ops  [at, del, ins, kind]
     * @return array<string, mixed>
     */
    private function tick(int $seq, array $ops = []): array
    {
        $prev = hash('sha256', $this->doc);
        $list = [];
        foreach ($ops as $op) {
            [$at, $del, $ins] = $op;
            $units = mb_convert_encoding($this->doc, 'UTF-16LE', 'UTF-8');
            $units = substr($units, 0, $at * 2).mb_convert_encoding($ins, 'UTF-16LE', 'UTF-8').substr($units, ($at + $del) * 2);
            $this->doc = mb_convert_encoding($units, 'UTF-8', 'UTF-16LE');
            $list[] = ['at' => $at, 'del' => $del, 'ins' => $ins, 'kind' => $op[3] ?? 'type'];
        }

        return ['seq' => $seq, 't' => 1_780_000_000_000 + $seq * 1000, 'ops' => $list, 'keys' => count($ops),
            'backspaces' => 0, 'idle_ms' => $ops === [] ? 1000 : 0, 'focus' => true, 'cursor' => 0,
            'doc_len' => intdiv(strlen(mb_convert_encoding($this->doc, 'UTF-16LE', 'UTF-8')), 2),
            'doc_hash' => hash('sha256', $this->doc), 'prev_hash' => $prev];
    }

    /**
     * @param  list<array<string, mixed>>  $ticks
     * @param  list<array<string, mixed>>  $pastes
     */
    private function send(Attempt $attempt, array $ticks, array $pastes = [], ?string $doc = null): TestResponse
    {
        return $this->postJson("/lms/attempts/{$attempt->id}/events", ['question_id' => $this->question->id,
            'ticks' => $ticks, 'pastes' => $pastes, 'doc' => $doc ?? $this->doc]);
    }

    private function code(Attempt $attempt): ?string
    {
        return Answer::query()->where('attempt_id', $attempt->id)->where('question_id', $this->question->id)->value('code');
    }

    public function test_the_replay_reproduces_the_document(): void
    {
        $attempt = $this->enter();
        // "pass" is at 16..20; positions count UTF-16 units, so the emoji counts 2
        $t1 = $this->tick(1, [[16, 4, 'return 1'], [0, 0, '# 😀 é', 'type']]);
        $t2 = $this->tick(2);
        $t3 = $this->tick(3, [[26, 0, "\n    "], [31, 0, '    ', 'type'], [0, 1, '', 'delete']]);
        $this->send($attempt, [$t1, $t2, $t3])->assertOk()->assertJson(['acked_seq' => 3]);

        $t4 = $this->tick(4, [[0, 0, 'x = 1  ', 'type']]);
        $this->send($attempt, [$t4])->assertOk()->assertJson(['acked_seq' => 4]);

        $this->assertSame($this->doc, $this->code($attempt));
        $this->assertStringContainsString('😀 é', $this->code($attempt));
        $events = AttemptEvent::query()->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame([1, 3, true, null], [$events[0]->seq_from, $events[0]->seq_to, $events[0]->hash_ok, $events[0]->flags]);
        $this->assertSame([4, 4, true, null], [$events[1]->seq_from, $events[1]->seq_to, $events[1]->hash_ok, $events[1]->flags]);
        // whitespace-only inserts are stored as sent (no trimming, no '' -> null)
        $this->assertSame('    ', $events[0]->batch['ticks'][2]['ops'][1]['ins']);
        $this->assertSame('', $events[0]->batch['ticks'][2]['ops'][2]['ins']);

        // the page continues the chain where the server is
        $this->withoutVite()->get('/lms/exam')->assertOk()->assertSee('data-editor="'.$this->question->id.'"', false)
            ->assertSee('"seq":5', false);
    }

    public function test_a_batch_sent_again_is_acknowledged_but_stored_once(): void
    {
        $attempt = $this->enter();
        $batch = [$this->tick(1, [[0, 0, 'a']]), $this->tick(2, [[1, 0, 'b']])];
        $this->send($attempt, $batch)->assertOk()->assertJson(['acked_seq' => 2]);
        $this->send($attempt, $batch)->assertOk()->assertJson(['acked_seq' => 2]);
        // a later batch that overlaps the stored one keeps only the new ticks
        $this->send($attempt, [$batch[1], $this->tick(3, [[2, 0, 'c']])])->assertOk()->assertJson(['acked_seq' => 3]);

        $this->assertSame(2, AttemptEvent::query()->count());
        $this->assertSame([3, 3], [AttemptEvent::query()->latest('id')->first()->seq_from, AttemptEvent::query()->latest('id')->first()->seq_to]);
        $this->assertSame(0, AttemptEvent::query()->where('hash_ok', false)->count());
        $this->assertSame('abc'.substr($this->doc, 3), $this->code($attempt));
    }

    public function test_a_tampered_hash_is_flagged_and_the_editor_text_kept(): void
    {
        $attempt = $this->enter();
        $tick = $this->tick(1, [[0, 0, 'print(42)']]);
        $tick['doc_hash'] = str_repeat('0', 64);
        $this->send($attempt, [$tick, $this->tick(2)])->assertOk()->assertJsonMissing(['flags']);

        $event = AttemptEvent::query()->sole();
        $this->assertFalse($event->hash_ok);
        $this->assertSame('hash_mismatch', $event->flags[0]['type']);
        $this->assertSame(1, $event->flags[0]['seq']);
        // the server's copy follows what the student sees, so no work is lost and the next batch replays
        $this->assertSame($this->doc, $this->code($attempt));
        $this->send($attempt, [$this->tick(3, [[0, 0, '#']])])->assertOk();
        $this->assertNull(AttemptEvent::query()->latest('id')->first()->flags);
    }

    public function test_ops_that_do_not_give_the_sent_document_are_flagged(): void
    {
        $attempt = $this->enter();
        $honest = $this->tick(1, [[0, 0, 'import os']]);
        // a client that reports a different edit than the one that produced the hashes
        $honest['ops'][0]['ins'] = 'import io';
        $this->send($attempt, [$honest])->assertOk();

        $event = AttemptEvent::query()->sole();
        $this->assertFalse($event->hash_ok);
        $this->assertSame(['hash_mismatch'], array_column($event->flags, 'type'));

        $this->send($attempt, [$this->tick(2, [[500, 0, 'x']])])->assertOk();
        $this->assertSame('bad_op', AttemptEvent::query()->latest('id')->first()->flags[0]['type']);
    }

    public function test_a_seq_gap_is_flagged(): void
    {
        $attempt = $this->enter();
        $this->send($attempt, [$this->tick(1, [[0, 0, 'a']])])->assertOk();
        $this->tick(2, []);     // never sent
        $this->send($attempt, [$this->tick(3, [[1, 0, 'b']])])->assertOk()->assertJson(['acked_seq' => 3]);

        $event = AttemptEvent::query()->latest('id')->first();
        $this->assertFalse($event->hash_ok);
        $this->assertSame([['type' => 'seq_gap', 'seq' => 3, 'expected' => 2]], $event->flags);
        $this->assertSame($this->doc, $this->code($attempt));
    }

    public function test_a_paste_is_stored_with_its_full_text(): void
    {
        $attempt = $this->enter();
        $text = "for i in range(10):\r\n    print(i)\n";
        $paste = ['seq' => 1, 'at' => 0, 'text' => $text, 'via' => 'paste', 'source' => 'external', 'blocked' => false,
            'chars' => 1, 'lines' => 1];
        $this->send($attempt, [$this->tick(1, [[0, 0, "for i in range(10):\n    print(i)\n", 'paste']])], [$paste])->assertOk();

        $event = AttemptEvent::query()->sole();
        $this->assertTrue($event->hash_ok);
        $this->assertNull($event->flags);
        $stored = $event->batch['pastes'][0];
        $this->assertSame($text, $stored['text']);
        // counted by the server, not taken from the browser
        $this->assertSame([34, 3, 'external', 'paste', 0], [$stored['chars'], $stored['lines'], $stored['source'], $stored['via'], $stored['at']]);
    }

    public function test_a_bulk_insert_without_a_paste_event_is_flagged(): void
    {
        $attempt = $this->enter();
        $this->send($attempt, [
            $this->tick(1, [[0, 0, "\n                    \n"]]),        // auto-indent: whitespace only
            $this->tick(2, [[0, 0, 'print("hello world")']]),           // 18 characters "typed" in one op
            $this->tick(3, [[0, 0, 'x = some_long_name(1)', 'paste']]), // a paste op with no paste record
            $this->tick(4, [[0, 0, 'abcdefghijklmnopqrstuvwxyz', 'undo']]),
        ])->assertOk();

        $flags = AttemptEvent::query()->sole()->flags;
        $this->assertSame([['bulk_insert', 2, 'type', 19], ['bulk_insert', 3, 'paste', 19]],
            array_map(fn ($f) => [$f['type'], $f['seq'], $f['kind'], $f['chars']], $flags));
        $this->assertTrue(AttemptEvent::query()->sole()->hash_ok);
    }

    public function test_a_line_move_is_not_a_bulk_insert_unless_its_text_is_new(): void
    {
        $attempt = $this->enter();
        $this->doc = "first_long_line_here = 1\nsecond_long_line_here = 2\n";
        Answer::query()->create(['attempt_id' => $attempt->id, 'question_id' => $this->question->id, 'code' => $this->doc]);
        // Alt+Down on line 1: one change swaps both lines
        $this->send($attempt, [$this->tick(1, [[0, 50, "second_long_line_here = 2\nfirst_long_line_here = 1", 'move']])])->assertOk();
        $this->assertNull(AttemptEvent::query()->sole()->flags);

        $this->send($attempt, [$this->tick(2, [[0, 0, "brand_new_code_from_elsewhere()\n", 'move']])])->assertOk();
        $this->assertSame('bulk_insert', AttemptEvent::query()->latest('id')->first()->flags[0]['type']);
    }

    public function test_block_log_records_the_blocked_paste_and_flags_a_paste_that_got_through(): void
    {
        $this->exam->update(['paste_policy' => 'block_log']);
        $attempt = $this->enter();
        $blocked = ['seq' => 1, 'at' => 4, 'text' => 'secret answer text', 'via' => 'paste', 'source' => 'external', 'blocked' => true];
        $this->send($attempt, [$this->tick(1)], [$blocked])->assertOk();
        $event = AttemptEvent::query()->sole();
        $this->assertNull($event->flags);
        $this->assertSame('secret answer text', $event->batch['pastes'][0]['text']);
        $this->assertTrue($event->batch['pastes'][0]['blocked']);

        $through = ['seq' => 2, 'at' => 0, 'text' => 'y', 'via' => 'drop', 'source' => 'internal', 'blocked' => false];
        $this->send($attempt, [$this->tick(2, [[0, 0, 'y', 'drop']])], [$through])->assertOk();
        $this->assertSame('paste_not_blocked', AttemptEvent::query()->latest('id')->first()->flags[0]['type']);
    }

    public function test_events_are_refused_when_locked_over_or_for_another_question(): void
    {
        $attempt = $this->enter();
        $attempt->update(['locked' => true]);
        $this->send($attempt, [$this->tick(1, [[0, 0, 'a']])])->assertStatus(423);

        $attempt->update(['locked' => false]);
        $mcq = Question::factory()->create(['exam_id' => $this->exam->id]);
        $this->postJson("/lms/attempts/{$attempt->id}/events", ['question_id' => $mcq->id, 'ticks' => [$this->tick(1)], 'doc' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('question_id');
        $other = Attempt::factory()->create(['exam_id' => $this->exam->id]);
        $this->postJson("/lms/attempts/{$other->id}/events", ['question_id' => $this->question->id, 'ticks' => [$this->tick(1)], 'doc' => ''])
            ->assertForbidden();

        $this->travelTo($attempt->deadline_at);
        $this->send($attempt, [$this->tick(1, [[0, 0, 'a']])])->assertStatus(409);
        $this->assertSame(0, AttemptEvent::query()->count());
        $this->assertNotNull($attempt->refresh()->submitted_at);    // overdue: graded at once
    }

    public function test_submit_keeps_the_replayed_code_as_final_code(): void
    {
        $attempt = $this->enter();
        $this->send($attempt, [$this->tick(1, [[16, 4, 'print(1)']])])->assertOk();
        $this->post("/lms/attempts/{$attempt->id}/submit")->assertRedirect('/lms/exam');

        $answer = Answer::query()->where('attempt_id', $attempt->id)->sole();
        $this->assertSame("def main():\n    print(1)\n", $answer->final_code);
        $this->send($attempt, [$this->tick(2, [[0, 0, '#']])])->assertStatus(409);
    }
}
