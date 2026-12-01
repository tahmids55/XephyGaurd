{{-- Exam settings fields, shared by "new exam" and "edit exam". $form names the form for old() input. --}}
@php
  $mine = old('_form') === $form;
  $val = fn (string $key, $default) => $mine ? old($key) : $default;
  $frozen = $frozen ?? false;
  $typeLocked = $typeLocked ?? false;
  $type = (string) $val('type', $exam?->type ?? '');
  $choice = (bool) $val('language_choice', $exam?->language_choice ?? false);
  $allowed = (array) $val('languages', $exam?->languages ?? \App\Lms\Models\Question::LANGUAGES);
  $names = ['c' => 'C', 'cpp' => 'C++', 'python' => 'Python', 'java' => 'Java'];
@endphp
<input type="hidden" name="_form" value="{{ $form }}">
<div class="stack" x-data="{ type: @js($type), choice: @js($choice) }">
{{-- js/lms-time.js shows this when the computer's timezone is not the lab's: a typed start time is read as lab time --}}
<div class="note warn" role="note" style="display:none" data-tz-check data-lab-tz="{{ $tz }}" data-lab-offset="{{ now()->setTimezone($tz)->utcOffset() }}"><span data-tz-text></span></div>
<div class="form-grid">
  <label class="field"><span>Exam type</span><select class="select" name="type" x-model="type" required @disabled($typeLocked)>
    @unless ($exam)<option value="" disabled @selected($type === '')>Choose the exam type</option>@endunless
    <option value="code" @selected($type === 'code')>Code playground</option>
    <option value="mcq" @selected($type === 'mcq')>Multiple choice (MCQ)</option>
  </select>@if ($typeLocked)<span class="small muted">Delete the questions to change the type.</span>@endif</label>
  <label class="field"><span>Title</span><input class="input" name="title" maxlength="160" value="{{ $val('title', $exam?->title) }}" required></label>
  <label class="field"><span>Lab session (optional)</span><select class="select" name="lab_session_id">
    <option value="">Not linked</option>
    @foreach ($sessions as $session)
    <option value="{{ $session->id }}" @selected((string) $val('lab_session_id', $exam?->lab_session_id) === (string) $session->id)>{{ $session->course }} · {{ $session->starts_at?->copy()->setTimezone($tz)->format('Y-m-d H:i') }} ({{ $session->status }})</option>
    @endforeach
  </select></label>
  <label class="field"><span title="Lab time ({{ $tz }}). Leave empty to start when the exam is opened.">Starts at (optional)</span><input class="input" type="datetime-local" name="starts_at" value="{{ $val('starts_at', $exam?->starts_at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i')) }}">@if ($exam && $exam->status !== 'closed' && ! $exam->hasStarted())<span class="small muted" data-starts-in="{{ $exam->secondsToStart() }}"></span>@endif</label>
  <label class="field"><span>Who can sign in</span><select class="select" name="sign_in" @disabled($frozen)>
    @foreach (['open' => 'Anyone with the PIN (types a roll number)', 'roster' => 'Roster students only'] as $value => $label)
    <option value="{{ $value }}" @selected($val('sign_in', $exam?->sign_in ?? 'open') === $value)>{{ $label }}</option>
    @endforeach
  </select>@if ($frozen)<span class="small muted">Fixed once students have entered.</span>@endif</label>
  <label class="field"><span>Duration (minutes)</span><input class="input" type="number" name="duration_min" min="1" max="720" value="{{ $val('duration_min', $exam?->duration_min ?? 60) }}" required></label>
  <label class="field"><span>{{ $exam ? 'New PIN (empty = keep)' : 'Exam PIN (4 or more characters)' }}</span><input class="input" name="pin" type="password" minlength="4" maxlength="64" autocomplete="new-password" @required(! $exam)></label>
  <label class="field" x-show="type === 'code'" x-cloak><span>Pasting in the code editor</span><select class="select" name="paste_policy">
    @foreach (['allow_log' => 'Allow and record', 'block_log' => 'Block and record'] as $value => $label)
    <option value="{{ $value }}" @selected($val('paste_policy', $exam?->paste_policy ?? 'allow_log') === $value)>{{ $label }}</option>
    @endforeach
  </select></label>
  <label class="field" x-show="type !== 'code'" x-cloak><span>Marks lost per wrong MCQ answer</span><input class="input" type="number" name="negative_mark" min="0" max="999" step="0.01" value="{{ $val('negative_mark', $exam?->negative_mark ?? 0) }}" required @disabled($frozen)></label>
  @if ($exam)
  <label class="field"><span>Status</span><select class="select" name="status" data-original="{{ $exam->status }}" data-writing="{{ $writing ?? 0 }}">
    @foreach (['draft' => 'Draft: students cannot sign in', 'open' => 'Open: students can sign in', 'closed' => 'Closed'] as $value => $label)
    <option value="{{ $value }}" @selected($val('status', $exam->status) === $value)>{{ $label }}</option>
    @endforeach
  </select></label>
  @endif
</div>
@unless ($frozen)
<input type="hidden" name="shuffle" value="0">
@endunless
<label class="check"><span class="switch"><input type="checkbox" name="shuffle" value="1" @checked($mine ? old('shuffle') : ($exam?->shuffle ?? true)) @disabled($frozen)><i></i></span> <span>Shuffle questions and options for each student</span></label>
<template x-if="type === 'code'"><div class="stack" style="--gap:10px">
  @unless ($frozen)<input type="hidden" name="language_choice" value="0">@endunless
  <label class="check"><span class="switch"><input type="checkbox" name="language_choice" value="1" x-model="choice" @disabled($frozen)><i></i></span> <span>Students choose the language (otherwise each question's language is fixed)</span></label>
  <div class="row" x-show="choice" style="gap:16px" role="group" aria-label="Languages students may choose">
    @foreach ($names as $value => $label)
    <label class="check"><input type="checkbox" name="languages[]" value="{{ $value }}" @checked(in_array($value, $allowed, true)) @disabled($frozen)> {{ $label }}</label>
    @endforeach
  </div>
</div></template>
</div>
