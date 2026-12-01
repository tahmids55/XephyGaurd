# LMS module: code editor + MCQ exams (implementation plan)

Target: one day. Every phase ends with passing tests (`php artisan test`) and one commit.

## Fixed decisions
- Lives in `server/` (Laravel 13, Blade + Alpine + Tailwind, Reverb). Namespace `App\Lms`, routes under `/lms`.
- DB: MySQL 8.4 (prod) and SQLite (dev/tests), so use `json` columns, not Postgres `jsonb`.
- Editor: **CodeMirror 6**, bundled with Vite (lab PCs are network-locked, no CDN). Now **Monaco** (P4 follow-up, DECISIONS #39).
- Code runs **on the CCC server**, never on the student PC, inside a **Piston** container
  (`127.0.0.1:2000`, not reachable from lab PCs). Docker Compose install only; the native install (F124) is out of scope for now.
- Students log in with roster `student_number` + a per-exam PIN. No staff account.
- Staff role check reuses the existing roles (F11): teacher = assistant and up.

## Tables
| table | key columns |
|---|---|
| `lms_exams` | title, lab_session_id (nullable), starts_at, duration_min, pin_hash, paste_policy (`allow_log`/`block_log`), shuffle, negative_mark, status (draft/open/closed) |
| `lms_questions` | exam_id, type (`mcq`/`code`), body, points, language, starter_code, position |
| `lms_options` | question_id, body, is_correct |
| `lms_test_cases` | question_id, stdin, expected_stdout, hidden, points |
| `lms_attempts` | exam_id, student_id, pc_id, started_at, deadline_at (server time), submitted_at, locked, score, teacher_score, comment |
| `lms_answers` | attempt_id, question_id, option_id (mcq), code (latest), final_code, auto_score |
| `lms_attempt_events` | attempt_id, question_id, seq_from, seq_to, batch (json: 1 s ticks + pastes + runs), hash_ok, received_at |
| `lms_runs` | attempt_id, question_id, language, code_hash, stdin, stdout, stderr, exit_code, time_ms, kind (`student`/`grade`) |

## Phases

### P1: Schema + student login
Migrations, models, factories. Student PIN login (`/lms/login`), throttled, session guard `student`.
Attempt is created on first entry; `deadline_at` is set by the server.
**Tests:** wrong PIN refused, closed exam refused, one attempt per student.

### P2: Teacher exam builder + MCQ
CRUD for exams/questions/options/test cases (Blade). Student MCQ page: per-student shuffled order
(seed = attempt id), autosave per answer, server timer, auto-submit at deadline, auto-grade with
optional negative marking.
**Tests:** grading, shuffle stable per attempt, answers refused after deadline.

### P3: Code runner (Piston)
Add `piston` service to `ccc-deploy/docker-compose*.yml` (no network for jobs, install C, C++, Python, Java).
`PistonClient` service; `POST /lms/attempts/{a}/run`: auth, not locked, before deadline, 1 run / 3 s,
queue with max 8 concurrent. Limits: CPU 3 s, wall 5 s, 256 MB, 64 procs, output 64 KB. Every run is
stored in `lms_runs`.
**Tests:** fake Piston (HTTP fake): limits passed, rate limit, locked attempt refused.

### P4: Editor + per-second fingerprint + paste capture
CodeMirror page per code question. Client records every change as ops `{at, del, ins, kind}` and
emits one tick per second: `seq, t, ops, keys, backspaces, idle_ms, focus, cursor, doc_len, doc_hash, prev_hash`.
Batches every 5 s to `POST /lms/attempts/{a}/events` (retry, ordered by seq).
Paste: `paste`/`drop` events capture the **full text**, `chars, lines, at`, and `source`
(`internal` if it equals the last in-editor copy, else `external`). Bulk insert > 15 chars without
a paste event = `bulk_insert` flag. `block_log` policy cancels the paste but still records it.
**Server** replays the ops per question and compares `doc_hash`; mismatch or a seq gap = flag.
**Tests:** replay reproduces the document, tampered hash flagged, seq gap flagged, paste stored.

### P5: Teacher live control (Reverb)
Private channel `lms.exam.{id}` (staff) and `lms.attempt.{id}` (student). Lock/unlock one student or
all: broadcast + `attempts.locked` (server refuses saves/runs while locked). Extend time, force submit.
Live grid: per student last tick, paste count, flags, lock state.
**Tests:** locked attempt refuses events/runs/answers, channel auth only for its owner.
**Done (for P7 docs):** teacher page `/lms/exams/{exam}/live` (+ `live.json`), `POST /lms/exams/{exam}/lock|extend|force-submit`
with optional `attempt_id` (none = everyone still writing; submitted attempts never touched; each change audited
per attempt: `lms.attempt.lock|unlock|extend`, `lms.submit` by=teacher). Push `attempt.changed` (Attempt::state():
locked, submitted, remaining_s, deadline_at; no flags) on `private-lms.attempt.{id}` + `private-lms.exam.{id}`;
students sign their channel at `POST /lms/broadcasting/auth` (only their session's attempt). Pages also poll
(`GET /lms/attempts/{a}/state`, `live.json`, every 5 s) because the dashboard has no Echo client and Reverb may be
down; a failed push never fails the action. A lock does not stop the clock (extend gives minutes back); the
student's own submit is refused (423) while locked, the deadline and teacher submits are not. Grid counts come from
new `lms_attempt_events.paste_count` / `flag_count` (backfilled).

### P6: Evaluation + review
Grade job runs hidden test cases through Piston (`kind=grade`). Review page: replay slider over
ticks, paste list with text and the part of the final code it came from, run history, flags, and
the student's XephyGuard alerts for the same lab session + PC. Teacher override score + comment.
CSV export of scores.
**Tests:** grading sums test-case points, override wins, export columns.
**Done (for P7 docs):** owner decisions 2026-12-01: **every** test case counts (hidden only hides it from students);
output matches after CRLF→LF, trailing spaces/tabs per line and trailing blank lines are ignored; a run must end
`ok`. `GradeAttempt` job (queued on a code exam's submit and by "Grade again"; unique per attempt; 50 s slices that
resume, skipping cases already graded for the same code + language; runner errors retried for 30 min, then
`lms_attempts.grade_error`); a failed dispatch never fails the submit. New columns: `lms_runs.test_case_id`,
`passed`, `status`; `lms_attempts.graded_at`, `grade_error`. Pages (assistant and up): `/lms/exams/{exam}/results`,
`results.csv` (columns in `ResultsController::CSV_COLUMNS` + `q1..qN` + `pastes, flags, comment`; text cells
starting with = + - @ get a leading '), `/lms/exams/{exam}/review/{attempt}` (every view audited:
`lms.review.view`), `POST .../review/{attempt}/score` (`lms.score.override`, comment text not in the audit log),
`POST /lms/exams/{exam}/grade`. Alerts on the review: same PC, in the exam's lab session, else between start and
submit. Paste trace: pasted lines of 4+ non-space chars looked up among the final code's lines.

### P7: Docs + ethics
`ETHICS.md`: separate LMS section (exam editor records every edit and pasted text, only inside the
exam editor, staff-only access, retention). Student notice text. `FEATURES.md` entries (F125+),
`PROTOCOL.md` LMS event format, `THREAT_MODEL.md` (sandbox escape, client tampering).
**Done:** ETHICS "LMS exams" (table of what the exam editor keeps, what it does not, access, decisions, retention,
research, student notice text); FEATURES section 21 (F128 sign-in, F129 builder, F130 MCQ paper, F131 editor record,
F132 runner, F133 live control, F134 grading/review/CSV) plus env vars, integrations, tables, retention; PROTOCOL
"LMS exam editor" (events format, flags, other student endpoints, `attempt.changed`); THREAT_MODEL #48-#52 (runner
escape, runner exhaustion, client tampering, sign-in as someone else, exam data leaks) and a privacy bullet;
DECISIONS #39. The notice is shown on `/lms/login` and `/notice` (`App\Lms\LmsNotice`, separate server commit).

## Out of scope today
Question bank import, cross-student plagiarism comparison, native-install sandbox (`isolate`).
