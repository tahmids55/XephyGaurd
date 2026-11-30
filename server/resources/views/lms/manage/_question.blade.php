{{-- One question with its options (mcq) or test cases (code). Every row is its own form; the page's "Save all"
     (js/lms-builder.js) sends the changed ones. Delete buttons act at once (data-immediate). --}}
@php
  $old = fn (string $form, string $key, $default) => old('_form') === $form ? old($key) : $default;
  $ticked = fn (string $form, string $key, bool $default) => old('_form') === $form ? (bool) old($key) : $default;
  $form = 'q'.$question->id;
@endphp
<section class="panel" id="q{{ $question->id }}">
  <div class="panel-head">
    <h2 class="h2">Question {{ $number }}</h2>
    <span class="chip plain">{{ $question->type === 'mcq' ? 'Multiple choice' : 'Code' }}</span>
    @if ($editable)
    <form method="post" action="{{ route('lms.questions.destroy', $question) }}" data-immediate @submit="if (! confirm('Delete this question?')) $event.preventDefault()">@csrf @method('DELETE')<button class="btn btn-sm btn-danger">Delete question</button></form>
    @endif
  </div>
  <div class="panel-body stack">
    <form class="stack" method="post" action="{{ route('lms.questions.update', $question) }}" data-save="question" data-label="Question {{ $number }}">
      @csrf @method('PUT')
      <input type="hidden" name="_form" value="{{ $form }}">
      <label class="field"><span>Question text</span><textarea class="textarea" name="body" maxlength="10000" required @disabled(! $editable)>{{ $old($form, 'body', $question->body) }}</textarea></label>
      <div class="form-grid">
        <label class="field"><span>Marks</span><input class="input" type="number" name="points" min="0" max="999" step="0.01" value="{{ $old($form, 'points', $question->points) }}" required @disabled(! $editable)></label>
        <label class="field"><span>Position (lower comes first)</span><input class="input" type="number" name="position" min="0" max="65535" value="{{ $old($form, 'position', $question->position) }}" @disabled(! $editable)></label>
        @if ($question->type === 'code')
        <label class="field"><span>{{ $question->exam->language_choice ? 'Language of the starter code' : 'Language' }}</span><select class="select" name="language" @disabled(! $editable)>
          @foreach (\App\Lms\Models\Question::LANGUAGES as $language)
          <option value="{{ $language }}" @selected($old($form, 'language', $question->language) === $language)>{{ $language }}</option>
          @endforeach
        </select></label>
        @endif
      </div>
      @if ($question->type === 'code')
      {{-- the line break after the opening tag is dropped by the browser, so a leading one in the value survives --}}
      <label class="field"><span>Starter code</span><textarea class="textarea mono" name="starter_code" rows="6" maxlength="16000" spellcheck="false" @disabled(! $editable)>
{{ $old($form, 'starter_code', $question->starter_code) }}</textarea></label>
      @endif
    </form>

    @if ($question->type === 'mcq')
    <div class="label">Options (mark the one correct answer)</div>
    @foreach ($question->options as $option)
    @php $form = 'o'.$option->id; @endphp
    <div class="row" style="flex-wrap:nowrap">
      <form class="row grow" style="flex:1;flex-wrap:nowrap" method="post" action="{{ route('lms.options.update', $option) }}" data-save="option" data-label="Question {{ $number }}, option {{ $loop->iteration }}">
        @csrf @method('PUT')
        <input type="hidden" name="_form" value="{{ $form }}">
        <input class="input" name="body" maxlength="2000" value="{{ $old($form, 'body', $option->body) }}" aria-label="Option text" required @disabled(! $editable)>
        <label class="check nw"><input type="checkbox" name="is_correct" value="1" @checked($ticked($form, 'is_correct', $option->is_correct)) @disabled(! $editable)> Correct</label>
      </form>
      @if ($editable)
      <form method="post" action="{{ route('lms.options.destroy', $option) }}" data-immediate>@csrf @method('DELETE')<button class="btn btn-sm btn-quiet">Delete</button></form>
      @endif
    </div>
    @endforeach
    @if ($editable)
    @php $form = 'o-new-'.$question->id; @endphp
    <form class="row" style="flex-wrap:nowrap" method="post" action="{{ route('lms.options.store', $question) }}" data-save="new-option" data-label="Question {{ $number }}, new option">
      @csrf
      <input type="hidden" name="_form" value="{{ $form }}">
      <input class="input" style="flex:1" name="body" maxlength="2000" value="{{ $old($form, 'body', '') }}" placeholder="New option (saved with Save all)" aria-label="New option text" required>
      <label class="check nw"><input type="checkbox" name="is_correct" value="1" @checked($ticked($form, 'is_correct', false))> Correct</label>
    </form>
    @endif
    @else
    <div class="label">Test cases (run when the exam is graded)</div>
    @foreach ($question->testCases->concat([null]) as $case)
    @continue($case === null && ! $editable)
    @php $form = $case ? 'c'.$case->id : 'c-new-'.$question->id; @endphp
    <div class="stack" style="--gap:8px;border:1px solid var(--border);border-radius:var(--r);padding:12px">
      <form class="stack" style="--gap:8px" method="post" action="{{ $case ? route('lms.cases.update', $case) : route('lms.cases.store', $question) }}" data-save="{{ $case ? 'case' : 'new-case' }}" data-label="Question {{ $number }}, {{ $case ? 'test case '.$loop->iteration : 'new test case' }}">
        @csrf
        @if ($case) @method('PUT') @endif
        <input type="hidden" name="_form" value="{{ $form }}">
        <div class="form-grid">
          <label class="field"><span>Input (stdin)</span><textarea class="textarea mono" name="stdin" maxlength="16000" spellcheck="false" @disabled(! $editable)>
{{ $old($form, 'stdin', $case?->stdin) }}</textarea></label>
          <label class="field"><span>Expected output (stdout)</span><textarea class="textarea mono" name="expected_stdout" maxlength="65535" spellcheck="false" @disabled(! $editable)>
{{ $old($form, 'expected_stdout', $case?->expected_stdout) }}</textarea></label>
        </div>
        <div class="row">
          <label class="check"><span>Marks</span> <input class="input input-sm" style="width:90px" type="number" name="points" min="0" max="999" step="0.01" value="{{ $old($form, 'points', $case?->points ?? 1) }}" required @disabled(! $editable)></label>
          <label class="check"><input type="checkbox" name="hidden" value="1" @checked($ticked($form, 'hidden', $case?->hidden ?? true)) @disabled(! $editable)> Hidden from students</label>
        </div>
      </form>
      @if ($case && $editable)
      <form method="post" action="{{ route('lms.cases.destroy', $case) }}" data-immediate>@csrf @method('DELETE')<button class="btn btn-sm btn-quiet">Delete test case</button></form>
      @endif
    </div>
    @endforeach
    @endif
  </div>
</section>
