

@extends('admin.layout')

@section('title', $announcement->exists ? 'Edit announcement' : 'New announcement')

@section('content')
    <div class="card" style="max-width: 850px; margin-inline: auto;">
        <div class="card-header">
            <h1>{{ $announcement->exists ? 'Edit announcement' : 'New announcement' }}</h1>
            <a class="btn btn-secondary" href="{{ $announcement->exists ? route('admin.announcements.show', $announcement) : route('admin.announcements.index') }}">Cancel</a>
        </div>
        <form method="POST" class="form-grid" action="{{ $announcement->exists ? route('admin.announcements.update', $announcement) : route('admin.announcements.store') }}">
            @csrf
            @if ($announcement->exists)
                @method('PUT')
            @endif

            <div class="form-group" style="grid-column: 1 / -1;">
                <label for="title">Title for admins</label>
                <input id="title" name="title" type="text" maxlength="150" value="{{ old('title', $announcement->title) }}" required>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
                <label for="announcement_type_id">Announcement type</label>
                <select id="announcement_type_id" name="announcement_type_id" required>
                    @foreach ($types as $type)
                        <option value="{{ $type->id }}" data-audience="{{ $type->default_audience }}" data-requires-link="{{ (int) $type->requires_link }}"
                            @selected((int) old('announcement_type_id', $announcement->announcement_type_id) === $type->id)>{{ $type->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
                <label for="message">Telegram message</label>
                <textarea id="message" name="message" dir="auto" rows="7" maxlength="4096" required>{{ old('message', $announcement->message) }}</textarea>
                <input type="hidden" name="include_menu_button" value="0">
                <label class="checkbox-label" style="margin-top: 0;">
                    <input type="checkbox" id="include_button" name="include_menu_button" value="1" @checked(old('include_menu_button', $announcement->include_menu_button))>
                    Include a button
                </label>
            </div>
            <fieldset id="button_fields" style="grid-column: 1 / -1; border: 0;">
                <div class="form-grid" style="padding: 0;">
                    <div class="form-group">
                        <label for="button_action">Button action</label>
                        <select id="button_action" name="button_action">
                            <option value="menu" @selected(old('button_action', $announcement->button_url ? 'link' : 'menu') === 'menu')>Open bot menu</option>
                            <option value="link" @selected(old('button_action', $announcement->button_url ? 'link' : 'menu') === 'link')>Open a link</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="button_text">Button text</label>
                        <input id="button_text" name="button_text" type="text" dir="auto" maxlength="64" value="{{ old('button_text', $announcement->button_text) }}" placeholder="Uses Open menu for a menu button">
                    </div>
                    <div id="button_url_fields" style="grid-column: 1 / -1;">
                        <div class="form-group">
                            <label for="button_url">Link URL</label>
                            <input id="button_url" name="button_url" type="text" inputmode="url" maxlength="2048" value="{{ old('button_url', $announcement->button_url) }}" placeholder="https://">
                        </div>
                    </div>
                </div>
            </fieldset>

            <div class="form-group" style="grid-column: 1 / -1; border-top: 1px solid var(--border); padding-top: 1rem;">
                <label for="audience_mode">Audience</label>
                <select id="audience_mode" name="audience_mode" required>
                    @foreach (\App\Models\Announcement::AUDIENCES as $mode => $label)
                        <option value="{{ $mode }}" @selected(old('audience_mode', $announcement->audience_mode) === $mode)>{{ $label }}</option>
                    @endforeach
                </select>
                <p style="color: var(--text-muted);">You’ll review the recipient list after saving the draft.</p>
            </div>
            <fieldset id="student_filters" style="grid-column: 1 / -1; border: 0;">
                @php
                    $selectedLanguages = session()->hasOldInput() ? (array) old('languages', []) : $announcement->languages;
                    $selectedPrograms = session()->hasOldInput() ? (array) old('program_ids', []) : ($announcement->program_ids ?? []);
                    $submissions = old('submissions', $announcement->without_submissions ? 'none' : ($announcement->minimum_submissions > 0 ? 'submitted' : 'any'));
                @endphp
                <div class="form-grid" style="padding: 0;">
                    <fieldset style="grid-column: 1 / -1; border: 0;">
                        <legend>Majors</legend>
                        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem 1rem;">
                            <input type="hidden" name="without_program" value="0">
                            <label class="checkbox-label" style="margin-top: 0.35rem;">
                                <input type="checkbox" name="without_program" value="1" @checked(old('without_program', $announcement->without_program))> Unassigned
                            </label>
                            @foreach ($programs as $program)
                                <label class="checkbox-label" style="margin-top: 0.35rem;">
                                    <input type="checkbox" name="program_ids[]" value="{{ $program->id }}" @checked(in_array($program->id, $selectedPrograms))>
                                    {{ $program->name }} ({{ $program->degree_level }})
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <fieldset aria-describedby="language_filter_help" style="grid-column: 1 / -1; border: 0;">
                        <legend>Preferred languages</legend>
                        <p id="language_filter_help" style="color: var(--text-muted);">Leave all languages unchecked to include students who haven’t chosen a language.</p>
                        <div style="display: flex; flex-wrap: wrap; gap: 1rem;">
                            @foreach (\App\Models\Announcement::LANGUAGES as $code => $language)
                                <label class="checkbox-label" style="margin-top: 0.35rem;">
                                    <input type="checkbox" name="languages[]" value="{{ $code }}" @checked(in_array($code, $selectedLanguages, true))>
                                    {{ $language }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="form-group">
                        <label for="joined_before">Joined before ({{ config('app.timezone') }})</label>
                        <input id="joined_before" name="joined_before" type="datetime-local" value="{{ old('joined_before', $announcement->joined_before?->format('Y-m-d\TH:i')) }}" style="padding: 0.55rem 0.75rem; border: 1px solid var(--border); border-radius: 8px;">
                    </div>
                    <div class="form-group">
                        <label for="submissions">File submissions</label>
                        <select id="submissions" name="submissions">
                            <option value="any" @selected($submissions === 'any')>Any</option>
                            <option value="submitted" @selected($submissions === 'submitted')>Has submitted files</option>
                            <option value="none" @selected($submissions === 'none')>Has never submitted a file</option>
                        </select>
                    </div>
                    <div id="minimum_fields">
                        <div class="form-group">
                            <label for="minimum_submissions">Minimum submissions</label>
                            <input id="minimum_submissions" name="minimum_submissions" type="number" min="1" step="1" value="{{ old('minimum_submissions', max(1, (int) $announcement->minimum_submissions)) }}">
                        </div>
                    </div>
                </div>
            </fieldset>
            <div style="grid-column: 1 / -1;">
                <button class="btn btn-primary" type="submit">Save draft</button>
            </div>
        </form>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const type = document.getElementById('announcement_type_id');
            const audience = document.getElementById('audience_mode');
            const filters = document.getElementById('student_filters');
            const includeButton = document.getElementById('include_button');
            const buttonFields = document.getElementById('button_fields');
            const action = document.getElementById('button_action');
            const label = document.getElementById('button_text');
            const url = document.getElementById('button_url');
            const urlFields = document.getElementById('button_url_fields');
            const submissions = document.getElementById('submissions');
            const minimum = document.getElementById('minimum_submissions');

            function updateFields() {
                const requiresLink = type.selectedOptions[0].dataset.requiresLink === '1';
                if (requiresLink) {
                    includeButton.checked = true;
                    action.value = 'link';
                }
                includeButton.disabled = requiresLink;
                action.disabled = requiresLink;
                buttonFields.disabled = buttonFields.hidden = !includeButton.checked;
                const showUrl = includeButton.checked && action.value === 'link';
                urlFields.hidden = url.disabled = !showUrl;
                url.required = label.required = showUrl;

                filters.disabled = filters.hidden = audience.value !== 'students';
                document.getElementById('minimum_fields').hidden = minimum.disabled = submissions.value !== 'submitted';
            }

            type.addEventListener('change', () => {
                const { audience: defaultAudience, requiresLink } = type.selectedOptions[0].dataset;
                audience.value = defaultAudience;
                if (action.disabled && requiresLink !== '1' && !url.value) {
                    action.value = 'menu';
                }
                updateFields();
            });
            [audience, includeButton, action, submissions].forEach(field => field.addEventListener('change', updateFields));
            updateFields();
        })();
    </script>
@endpush
