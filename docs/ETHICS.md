# Privacy and ethics statement

*For the university's ethics review. Adapt names, contacts and retention periods to your institution.*

## Purpose
XephyGuard keeps lab **tests** fair by blocking AI tools and making their use visible, while leaving
students free to browse and learn during normal lab time. It produces research evidence on how well
such controls work.

## What is collected

| Data | Always-on (no session) | Practice | Test |
|---|---|---|---|
| AI-related programs, extensions, local model files, VM/container use | ✓ | ✓ | ✓ |
| Network adapter changes (hotspot, VPN), USB devices | ✓ | ✓ | ✓ |
| Connections to an outside host on a tunnel port (SSH, VPN, SOCKS, Tor): program name, destination address and port — **never the traffic** | – | ✓ | ✓ |
| Name of the focused application | – | ✓ | ✓ |
| Window titles | – | off / app name (default) | configurable |
| Typing rhythm per 5 s (counts and intervals — **never which keys**) | – | ✓ | ✓ |
| Copy/paste size, line count, "looks like code" flag — **never the text** | – | ✓ | ✓ |
| Work-folder save timestamps and size changes — **never file contents** | – | – | ✓ |
| Blocked website attempts (host name, never the path or query). In a session whose profile picks allowlist templates (F135) also **every host the allowlist refuses**, which includes the PC's own background traffic (OS updates, browser and system services); known OS and browser service hosts (`data/network/proxy.yaml` `allowlist_quiet_hosts`) are refused but only counted, never recorded by name; at most one record per PC and host per 5 minutes (TLS without a host name: one per PC per 5 minutes) and 30 per PC per minute, shown to staff apart from blocklist hits, never counted in a score | – | if blocking (an allowlist counts) | ✓ |
| Visited hosts/paths of allowed sites (never the query string, so never search terms) and visits to known AI/IDE sites (`observed`: host and first path segment only), both recorded only with this setting on and during a session, never outside class | – | off by default | off by default |
| Live screen view by lab staff (on demand, not stored; every view is logged in `screen_view_audits`) | on request | on request | on request |
| Streaming cost while viewed: frames/s, kbit/s, CPU % and throttle level (numbers only, in the heartbeat) | on request | on request | on request |
| Screenshot saved as evidence by an instructor, only from their own open audited live view (with a note; saving and every viewing audited; deleted with raw data) | on request | on request | on request |
| Alert context snapshot: copies of data in this table that the CCC already holds (rule, reasons, process list, window/tab titles, recent events), frozen when an alert is raised | – | ✓ | ✓ |
| Automatic screenshot when a serious alert is raised (one still image, policy opt-in, off by default, at most 1 per PC per 30 s, never of a privacy-masked window, stored and audited like a staff screenshot, deleted with raw data; the notice says so when on) | – | if enabled | if enabled |

**Never collected:** typed characters, clipboard text, continuous screen recordings, passwords,
personal messages, file contents, microphone or camera. Keystrokes and clipboard text are reduced to
numbers on the PC (`agent/core/src/keystats.cpp`, `paste.cpp`) and the originals are discarded
immediately.
The CCC enforces the same rules again on arrival: it stores only the fields listed per event type in
docs/PROTOCOL.md and drops window titles the PC's title setting does not allow, so a modified agent
cannot widen what is kept.
**One exception, by design:** the CCC's own exam editor (LMS, see "LMS exams" below) records what a student
writes and pastes **inside that editor** during an exam they signed in to. That is the exam answer being handed
in, not monitoring of the PC; the agent's rules above are unchanged.

Monitor layout (screen Step 35): the number of monitors and each one's position and size in pixels (a few numbers), sent to the viewer during a staff-requested live view so it can offer a monitor picker; no names, no content, not stored.

Live view pointer position (screen Step 34): two numbers (x, y), up to 30 per second, sent only during a staff-requested live view and never while the screen is masked; not stored, no cursor image, not logged.

## Web traffic decryption
The CCC filters websites by host name without decrypting them. Only for PCs in a Test or AI-blocking session, and
only for the exact search hosts in the lab's list (by default Google, Bing, Hugging Face, DuckDuckGo and Brave Search
pages, `data/network/proxy.yaml`), the proxy decrypts the page to switch off AI summaries and block AI paths. Sub-sites
of those hosts are not decrypted unless the lab adds them on purpose. A host named by one of the session's blocked-path
rules (for example hf.co for `hf.co/chat`, aws.amazon.com for `aws.amazon.com/q` in Test mode) is decrypted as well, that exact host
only, so the rule can block the path. Sign-in, mail, document, calendar and chat hosts
(for example accounts.google.com, mail.google.com, docs.google.com, login.live.com, outlook.office.com) are never
decrypted, even if the list asks for them. Nothing from a decrypted page is stored except what the table above lists.

## Screen privacy mask
A live screen view never shows the content of windows on the CCC's privacy list (password managers, online banking,
private browser windows and similar; the list is set by the lab admins, not built into the agent). While the focused
window matches the list, the PC sends a grey "masked" placeholder instead of pixels, and the viewer sees that the
picture is hidden. The mask also applies when the PC cannot tell which window is focused or the list cannot be read:
the picture is hidden, never shown. To decide this, the session helper keeps the name and title of the focused
window in memory on the PC; they are not sent anywhere for this purpose and are discarded when the helper stops.
Window names and titles are sent to the CCC only under the existing "Name of the focused application" and
"Window titles" settings above.

## LMS exams (the CCC's exam editor)
The CCC also runs exams in the browser (`/lms`, FEATURES F128–F134): multiple-choice papers and code questions
answered in a code editor, with the code run on the CCC. A student signs in with the exam's PIN and either their
roster student number (roster exams) or a roll number they type themselves (open exams, no roster needed; linked
to a roster student only when it matches one, and nothing is added to the roster). Unlike the agent, the exam editor keeps **what the student writes and pastes**, because that is the
answer being marked and the teacher must be able to check that it is the student's own work. It records **only
inside the exam editor**, only between sign-in and submit, and only for the exam the student signed in to.

| Data (only for an exam the student signed in to) | Kept for |
|---|---|
| Sign-in: roster student number or typed roll number, exam, the PC (found by its lab address) and that address, time; every sign-in, and every refused sign-in of an open-exam roll from another PC, also goes to the audit log | report period (attempt) |
| Chosen MCQ options and, where allowed, the chosen programming language | report period |
| Code editor, once per second while it is open: every change (position, length deleted, text inserted, and its kind: typed, deleted, pasted, dropped, line move, undo, redo), the number of key presses and of Backspace/Delete presses (not which keys), idle time, whether the editor had the focus, cursor position, code length and a SHA-256 of the code | raw period |
| Paste or drag-and-drop **into the exam editor**: the **full text** (up to 64 KB), its size and line count, where it went, and whether it equals the student's last copy from an exam editor (`internal`) or came from elsewhere (`external`). With the exam's "block paste" setting the paste is refused, but **its text is still recorded** | raw period |
| The code as it stands (autosaved) and as submitted | report period |
| Runs: SHA-256 of the code, the input the student typed into the run box, output, exit code, time; grading runs of the submitted code on the teacher's test cases | raw period |
| Integrity flags from the server's replay of the edits (missing or out-of-order seconds, code that does not match the recorded edits, more than 15 characters inserted without a paste, a paste under "block paste") | raw period (with the edits) |
| Automatic score, teacher's score and comment | report period |

**Not recorded by the exam editor:** anything outside it (other windows, browser tabs or programs), the clipboard
unless its content is pasted or dropped into the editor, the exam PIN (only its hash is stored, per exam), and
nothing at all before sign-in or after submit. Text copied **from** the exam editor is kept only in the page's
memory, to tell an internal paste from an external one, and is never sent.

**Who sees it:** staff with the assistant role and up (assistant, instructor, admin), the same people who build
exams; it is not limited to the exam's author. Opening a student's review page is audited (`lms.review.view`), as
are score overrides (without the comment text) and CSV exports. Students see their own code, runs, answers and time;
they do not see the integrity flags, so a modified page cannot learn how to avoid them.

**Decisions:** the automatic score comes only from the answers (correct MCQ options, passed test cases). The
integrity flags and the paste record never change a score: they are shown to the teacher for review, and the
teacher can override the score with a comment. Students should be told what a flag was before any action is
taken. The roster exemption (F56) does not yet hide exam-editor flags; the teacher sees the exemption on the
roster only.

**Retention:** edits, pastes, flags and runs follow the raw-data period (default 140 days); attempts, answers
(including the submitted code), scores and comments follow the report period (default 5 years). The daily
retention purge removes them (`RetentionRegistry`). An exam that a student has entered cannot be deleted.

**Research:** exam-editor data is not part of the research export.

**Student notice (exam sign-in page and `/notice`)**, generated with the lab's retention periods so it cannot
drift from them (`App\Lms\LmsNotice`):

> When you sign in to an exam, the exam server records your roll or student number, the PC you use and the time. In a
> code question, the exam editor sends every change you make to the server, second by second: what you type,
> delete, undo or move, how long you pause, and whether the editor is in front. Anything you paste or drag into
> the editor is recorded with its full text, also when the exam blocks pasting. Every run is recorded with its
> input and output. Only the exam editor is recorded: not other windows, tabs or programs, and not your
> clipboard unless you paste into the editor. Your teachers can replay your work and see your pastes to check
> that it is your own; every look is logged. These checks never change your mark by themselves: a person reviews
> them first. The edit and paste record is deleted after *N* days; your answers and marks are kept for *M* days
> for appeals.

## Transparency
* An always-visible indicator on every PC ("Monitored by XephyGuard · mode: Test").
* A login banner on Windows and Linux.
* A public page on the CCC (`http://<ccc>/notice`) explaining the table above.
* The notice text (indicator and `/notice`) is the lab's own text plus sentences generated from the screen features
  that are really on (live view, screenshot evidence), so a custom text cannot leave them out.
* The exam sign-in page (`/lms/login`) shows the LMS student notice above before the student enters an exam, and
  `/notice` repeats it in its own section.
* In a session whose profile picks allowlist templates (F135), the notice of each such PC adds a generated sentence:
  the names of the allowed templates, that other websites are refused, and that the name of each refused website is
  recorded (never the page or a search), also for websites the computer contacts by itself in the background.
  `/notice` lists the allowed templates of the running session with their domains (up to 40 per template; a longer
  one shows its count) and its table row on blocked websites says the same.
* Students may ask to see the data recorded about them.

## Decisions
XephyGuard only raises **flags for human review**. Every score lists the signals that produced it and
what the system could not observe. No sanction is applied automatically. Instructors are asked to
discuss flags with the student before acting. Students with accommodations can be marked exempt; their
behavioral signals are then ignored and the exemption is logged.
The scoring service reads from the roster only what it needs to link a score to a student: the
internal id, the OS login and the exemption flag and reason. It never reads names, student numbers
or research pseudonyms.

## Retention and access
* Raw events, commands (including message text sent to students) and evidence images: deleted after the configured period (default 140 days ≈ one semester).
* Reports, scores, alerts, screen-view audits and student–PC assignments: kept for the configured period (default 5 years) for academic-integrity appeals.
* LMS exams: edit and paste records, integrity flags and runs follow the raw period; attempts, answers, scores and
  comments the report period (see "LMS exams").
* Access by role (admin / instructor / assistant); every action is recorded in an append-only audit log.

## Research use
Research data is exported **only for students with a current research consent**, under a random
pseudonym, without names, logins or student numbers. Withdrawal of consent excludes the student from
all later exports. Participation in research has no effect on grades; the monitoring itself applies
to all students as a course policy, independent of research consent.

---

## Consent form template (research use)

**Study:** Measuring the effectiveness of AI-use controls in programming labs
**Researchers:** ______________________ **Contact:** ______________________
**Ethics approval no.:** ______________

During lab sessions the lab computers record the information described in the table above as part of
the course policy. This form asks only whether that information may **also** be used for research.

* If you agree, your data will be analysed under a pseudonym (e.g. `P-3F9A21C0`). Results are
  published only in aggregate. No names, logins or student numbers leave the university.
* You may withdraw at any time by telling the course staff. Data already published in aggregate
  cannot be removed; future exports will exclude you.
* Saying no has **no effect** on your grades or on how you are treated in the course.

☐ I agree that my lab-session data may be used for research as described.
☐ I do not agree.

Name: ______________________ Student no.: ______________ Date: __________ Signature: __________

*(Staff record the answer under Roster → Research consent; the form version is stored with it.)*
