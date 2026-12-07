@extends('admin.layout')

@section('title', $announcement->title)

@section('content')
    <div class="card">
        <div class="card-header">
            <div>
                <h1>{{ $announcement->title }}</h1>
                <p>{{ $announcement->type?->name ?? 'General' }} · {{ $announcement->queued_at ? 'Queued '.$announcement->queued_at->format('d M Y, H:i') : 'Draft' }}</p>
            </div>
            <a class="btn btn-secondary" href="{{ route('admin.announcements.index') }}">All announcements</a>
        </div>
        <div style="padding: 1.5rem; display: grid; gap: 1.25rem;">
            <div>
                <h2>Message preview</h2>
                <p dir="auto" style="white-space: pre-wrap; overflow-wrap: anywhere; padding: 1rem; background: var(--bg); border-radius: 8px;">{{ $announcement->message }}</p>
                @if ($announcement->include_menu_button)
                    <p style="margin-top: 0.5rem; overflow-wrap: anywhere;">
                        <span class="badge badge-primary" dir="auto">{{ $announcement->button_text ?? __('bot.menu.open_menu', [], 'en') }}</span>
                        {{ $announcement->button_url ?? 'Opens the bot menu' }}
                    </p>
                @endif
            </div>
            <div>
                <h2>Audience</h2>
                <p>{{ \App\Models\Announcement::AUDIENCES[$announcement->audience_mode] }}</p>
                @if ($announcement->audience_mode === \App\Models\Announcement::STUDENTS)
                    <dl style="margin-top: 0.5rem; display: grid; grid-template-columns: max-content 1fr; gap: 0.35rem 1rem;">
                        <dt>Majors</dt>
                        <dd>
                            @php($majors = $announcement->without_program ? $programs->concat(['Unassigned']) : $programs)
                            {{ $majors->isNotEmpty() ? $majors->implode(', ') : ($announcement->program_ids ? 'Selected majors unavailable' : 'Any') }}
                        </dd>
                        <dt>Languages</dt>
                        <dd>{{ $announcement->languages ? implode(', ', array_intersect_key(\App\Models\Announcement::LANGUAGES, array_flip($announcement->languages))) : 'Any' }}</dd>
                        <dt>File submissions</dt>
                        <dd>{{ $announcement->without_submissions ? 'None' : ($announcement->minimum_submissions > 0 ? 'At least '.$announcement->minimum_submissions : 'Any') }}</dd>
                        <dt>Joined before</dt><dd>{{ $announcement->joined_before?->format('d M Y, H:i') ?? 'Any time' }}</dd>
                    </dl>
                @endif
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 0.5rem;">
                @if (!$announcement->queued_at)
                    @if ($announcement->audience_mode === \App\Models\Announcement::SELECTED_USERS)
                        <a class="btn btn-secondary" href="{{ route('admin.announcements.select-users', $announcement) }}">Select users ({{ $recipientCount }})</a>
                    @endif
                    <form method="POST" action="{{ route('admin.announcements.review', $announcement) }}">
                        @csrf
                        <button type="submit" class="btn {{ $announcement->review_token ? 'btn-secondary' : 'btn-primary' }}">{{ $announcement->review_token ? 'Refresh recipient list' : 'Review recipients' }}</button>
                    </form>
                    <a class="btn btn-secondary" href="{{ route('admin.announcements.edit', $announcement) }}">Edit draft</a>
                    <form method="POST" action="{{ route('admin.announcements.destroy', $announcement) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger">Delete draft</button>
                    </form>
                @elseif (($counts[\App\Models\AnnouncementDelivery::PENDING] ?? 0) > 0)
                    <form method="POST" action="{{ route('admin.announcements.queue', $announcement) }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary">Resume pending deliveries</button>
                    </form>
                @endif
                @if ($canTestSend)
                    <form method="POST" action="{{ route('admin.announcements.test', $announcement) }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary">Send test to my Telegram</button>
                    </form>
                @else
                    <p style="color: var(--text-muted);">Link your Telegram account to send a test.</p>
                @endif
            </div>
        </div>
    </div>

    @if ($deliveries)
        <div class="card">
            <div class="card-header">
                <div>
                    <h2>{{ $announcement->queued_at ? 'Delivery results' : 'Reviewed recipients' }}</h2>
                    <p>{{ $recipientCount }} {{ $recipientCount === 1 ? 'recipient' : 'recipients' }}{{ $search !== '' ? ' · '.$deliveries->total().' matching your search' : '' }}</p>
                </div>
                @if (!$announcement->queued_at && $canSendReviewed)
                    <form method="POST" action="{{ route('admin.announcements.queue', $announcement) }}">
                        @csrf
                        <input type="hidden" name="review_token" value="{{ $announcement->review_token }}">
                        <button type="submit" class="btn btn-primary">Send to {{ $recipientCount }} {{ $recipientCount === 1 ? 'recipient' : 'recipients' }}</button>
                    </form>
                @endif
            </div>
            @if (!$announcement->queued_at && !$canSendReviewed)
                <p style="padding: 1rem 1.5rem;">Refresh the recipient list to exclude your account when you send to admins.</p>
            @endif
            @if ($announcement->queued_at)
                <div style="padding: 1rem 1.5rem; display: flex; flex-wrap: wrap; gap: 0.5rem;">
                    @foreach (\App\Models\AnnouncementDelivery::STATUSES as $status => $label)
                        <span class="badge badge-secondary">{{ $label }} · {{ $counts[$status] ?? 0 }}</span>
                    @endforeach
                </div>
                @if (($counts[\App\Models\AnnouncementDelivery::UNCONFIRMED] ?? 0) > 0)
                    <p style="padding: 0 1.5rem 1rem;">Unconfirmed messages may already have reached the recipient.</p>
                @endif
            @endif
            <form method="GET" action="{{ route('admin.announcements.show', $announcement) }}" style="padding: 1rem 1.5rem;">
                <label for="recipient_search">Search recipients</label>
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; margin-top: 0.35rem;">
                    <input type="text" id="recipient_search" name="search" value="{{ $search }}" maxlength="100" placeholder="Name, username, or major" style="flex: 1; min-width: 12rem;">
                    <button class="btn btn-secondary" type="submit">Search</button>
                    @if ($search !== '')
                        <a class="btn btn-secondary" href="{{ route('admin.announcements.show', $announcement) }}">Clear</a>
                    @endif
                </div>
            </form>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Recipient</th><th scope="col">Username</th><th scope="col">Major</th>
                            @if ($announcement->queued_at)
                                <th scope="col">Status</th><th scope="col">Sent at</th><th scope="col">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($deliveries as $delivery)
                            <tr>
                                <td>{{ $delivery->user ? trim($delivery->user->first_name.' '.$delivery->user->last_name) : 'Deleted account' }}</td>
                                <td>{{ $delivery->user?->username ? '@'.$delivery->user->username : '—' }}</td>
                                <td>
                                    @if ($delivery->user?->program)
                                        {{ $delivery->user->program->name }} ({{ $delivery->user->program->degree_level }})
                                    @else
                                        {{ $delivery->user ? 'Unassigned' : '—' }}
                                    @endif
                                </td>
                                @if ($announcement->queued_at)
                                    <td>{{ \App\Models\AnnouncementDelivery::STATUSES[$delivery->status] }}{{ $delivery->telegram_error_code ? ' (Telegram '.$delivery->telegram_error_code.')' : '' }}</td>
                                    <td>{{ $delivery->sent_at?->format('d M Y, H:i') ?? '—' }}</td>
                                    <td>
                                        @if ($delivery->status === \App\Models\AnnouncementDelivery::FAILED && $delivery->user)
                                            <form method="POST" action="{{ route('admin.announcements.retry', [$announcement, $delivery]) }}">
                                                @csrf
                                                <button class="btn btn-secondary btn-sm" type="submit">Retry delivery</button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $announcement->queued_at ? 6 : 3 }}">No recipients match your search.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $deliveries->links() }}
        </div>
    @endif
@endsection
