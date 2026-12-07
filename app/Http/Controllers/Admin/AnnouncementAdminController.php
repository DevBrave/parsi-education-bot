<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendAnnouncementDelivery;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\AnnouncementType;
use App\Models\Program;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class AnnouncementAdminController extends Controller
{
    public function index(Request $request): View
    {
        $this->admin($request);

        return view('admin.announcements.index', [
            'announcements' => Announcement::with('type')->withCount('deliveries')->latest('id')->paginate(20),
        ]);
    }

    public function create(Request $request): View
    {
        $this->admin($request);

        return $this->form(new Announcement(['languages' => [], 'audience_mode' => Announcement::STUDENTS, 'include_menu_button' => true]));
    }

    public function store(Request $request): RedirectResponse
    {
        $admin = $this->admin($request);
        $announcement = Announcement::create($this->fields($request) + ['created_by' => $admin->id]);

        return to_route('admin.announcements.show', $announcement)->with('success', 'Draft saved.');
    }

    public function show(Request $request, Announcement $announcement): View
    {
        $admin = $this->admin($request);

        $announcement->load('type');
        $search = $this->searchTerm($request);
        $counts = $announcement->deliveries()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $deliveries = null;

        if ($announcement->queued_at || $announcement->review_token) {
            $query = $announcement->deliveries()->with('user.program');
            if ($search !== '') {
                $users = User::query()->select('id');
                $this->searchUsers($users, $search);
                $query->whereIn('user_id', $users);
            }
            $deliveries = $query->orderBy('id')->paginate(30)->withQueryString();
        }

        return view('admin.announcements.show', [
            'announcement' => $announcement,
            'counts' => $counts,
            'deliveries' => $deliveries,
            'search' => $search,
            'recipientCount' => $counts->sum(),
            'programs' => $announcement->program_ids ? Program::whereKey($announcement->program_ids)->pluck('name') : collect(),
            'canSendReviewed' => $announcement->audience_mode !== Announcement::ADMINS || $announcement->reviewed_by === $admin->id,
            'canTestSend' => $admin->telegram_user_id > 0,
        ]);
    }

    public function edit(Request $request, Announcement $announcement): View
    {
        $this->admin($request);
        abort_if($announcement->queued_at !== null, 409, 'Queued announcements are kept for delivery history.');

        return $this->form($announcement);
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->admin($request);
        abort_if($announcement->queued_at !== null, 409, 'Queued announcements are kept for delivery history.');
        $fields = $this->fields($request);

        DB::transaction(function () use ($announcement, $fields): void {
            $draft = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            abort_if($draft->queued_at !== null, 409, 'Queued announcements are kept for delivery history.');
            if ($draft->audience_mode !== Announcement::SELECTED_USERS || $fields['audience_mode'] !== Announcement::SELECTED_USERS) {
                $draft->deliveries()->delete();
            }
            $draft->update($fields + ['review_token' => null, 'reviewed_by' => null]);
        });

        return to_route('admin.announcements.show', $announcement)->with('success', 'Draft updated.');
    }

    public function destroy(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->admin($request);
        $deleted = Announcement::query()->whereKey($announcement->id)->whereNull('queued_at')->delete();
        abort_unless($deleted === 1, 409, 'Queued announcements are kept for delivery history.');

        return to_route('admin.announcements.index')->with('success', 'Draft deleted.');
    }

    public function selectUsers(Request $request, Announcement $announcement): View
    {
        $this->admin($request);
        abort_unless($announcement->audience_mode === Announcement::SELECTED_USERS && $announcement->queued_at === null, 409);

        $search = $this->searchTerm($request);
        $users = Announcement::reachableUsers()->with('program');
        $this->searchUsers($users, $search);
        $users = $users->orderBy('first_name')->orderBy('id')->paginate(20)->withQueryString();
        $selected = $announcement->deliveries()->where('status', AnnouncementDelivery::SELECTED);

        return view('admin.announcements.select-users', [
            'announcement' => $announcement,
            'users' => $users,
            'search' => $search,
            'selectedIds' => (clone $selected)->whereIn('user_id', $users->pluck('id'))->pluck('user_id')->all(),
            'selectedCount' => $selected->whereNotNull('user_id')->count(),
        ]);
    }

    public function selectUser(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->admin($request);
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1'], 'selected' => ['required', 'boolean']]);

        DB::transaction(function () use ($request, $announcement, $data): void {
            $record = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            abort_unless($record->audience_mode === Announcement::SELECTED_USERS && $record->queued_at === null, 409);

            if ($request->boolean('selected')) {
                $user = Announcement::reachableUsers()->lockForUpdate()->findOrFail($data['user_id']);
                $record->deliveries()->firstOrCreate(['user_id' => $user->id], ['status' => AnnouncementDelivery::SELECTED]);
            } else {
                $record->deliveries()->where('user_id', $data['user_id'])->delete();
            }

            $record->update(['review_token' => null, 'reviewed_by' => null]);
        }, 3);

        return back();
    }

    public function review(Request $request, Announcement $announcement): RedirectResponse
    {
        $admin = $this->admin($request);

        $count = DB::transaction(function () use ($announcement, $admin): int {
            $record = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            abort_if($record->queued_at !== null, 409, 'Queued announcements are kept for delivery history.');
            if ($record->audience_mode === Announcement::STUDENTS && ! $record->hasStudentFilters()) {
                throw ValidationException::withMessages(['audience' => 'Choose a student filter or select All students.']);
            }

            $recipients = $record->matchingRecipients($admin->id)->orderBy('users.id')->lockForUpdate()->pluck('users.id');
            $record->deliveries()->delete();
            $now = now();
            foreach ($recipients->chunk(200) as $chunk) {
                AnnouncementDelivery::insert($chunk->map(fn (int $userId) => [
                    'announcement_id' => $record->id,
                    'user_id' => $userId,
                    'status' => AnnouncementDelivery::SELECTED,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $record->update([
                'review_token' => $recipients->isNotEmpty() ? (string) Str::uuid() : null,
                'reviewed_by' => $recipients->isNotEmpty() ? $admin->id : null,
            ]);

            return $recipients->count();
        }, 3);

        $response = to_route('admin.announcements.show', $announcement);

        return $count > 0 ? $response : $response->with('info', 'No eligible recipients match this audience.');
    }

    public function testSend(Request $request, Announcement $announcement, TelegramService $telegram): RedirectResponse
    {
        $admin = $this->admin($request);
        abort_unless($admin->telegram_user_id > 0, 422, 'Link your Telegram account before sending a test.');

        try {
            $response = $telegram->sendAnnouncement($admin, $announcement);
            if ($response->successful() && $response->json('ok') === true) {
                return back()->with('success', 'Test sent to your Telegram account.');
            }
        } catch (ConnectionException) {
            return back()->with('error', 'Telegram did not confirm the test send. Check your chat before trying again.');
        }

        return back()->with('error', 'Telegram could not send the test. Make sure your account has started the bot.');
    }

    public function queue(Request $request, Announcement $announcement): RedirectResponse
    {
        $admin = $this->admin($request);
        if (! $this->backgroundQueueAvailable()) {
            return back()->with('error', 'Announcements require a background queue worker.');
        }

        DB::transaction(function () use ($announcement, $admin, $request): void {
            $record = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            if ($record->queued_at !== null) {
                return;
            }

            if (! $record->review_token || $record->review_token !== $request->input('review_token')
                || ($record->audience_mode === Announcement::ADMINS && $record->reviewed_by !== $admin->id)) {
                throw ValidationException::withMessages(['audience' => 'Review the current recipient list before sending.']);
            }

            $count = $record->deliveries()->where('status', AnnouncementDelivery::SELECTED)->update(['status' => AnnouncementDelivery::PENDING]);
            if ($count === 0) {
                throw ValidationException::withMessages(['audience' => 'There are no reviewed recipients to send to.']);
            }
            $record->update(['queued_at' => now()]);
        }, 3);

        $pending = $announcement->deliveries()
            ->where('status', AnnouncementDelivery::PENDING)
            ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->orderBy('id')
            ->pluck('id');
        if ($pending->isEmpty()) {
            return back()->with('info', 'No deliveries are ready to queue.');
        }

        if (! $this->dispatchDeliveries($pending->all())) {
            return back()->with('error', 'The queue is unavailable. Use Resume pending deliveries when it is ready.');
        }

        log_rbac('Announcement deliveries queued', $admin, [
            'announcement_id' => $announcement->id,
            'count' => $pending->count(),
        ]);

        return back()->with('success', 'Announcement queued for '.$pending->count().' deliveries.');
    }

    public function retry(Request $request, Announcement $announcement, AnnouncementDelivery $delivery): RedirectResponse
    {
        $admin = $this->admin($request);
        abort_unless($announcement->deliveries()->whereKey($delivery->id)->exists(), 404);
        abort_if($announcement->queued_at === null, 409);
        if (! $this->backgroundQueueAvailable()) {
            return back()->with('error', 'Announcements require a background queue worker.');
        }

        $updated = $announcement->deliveries()->whereKey($delivery->id)
            ->where('status', AnnouncementDelivery::FAILED)
            ->whereNotNull('user_id')
            ->update(['status' => AnnouncementDelivery::PENDING, 'retry_at' => null, 'telegram_error_code' => null]);
        if ($updated !== 1) {
            return back()->with('info', 'Only failed deliveries to an existing account can be retried.');
        }

        if (! $this->dispatchDeliveries([$delivery->id])) {
            return back()->with('error', 'The queue is unavailable. Use Resume pending deliveries when it is ready.');
        }

        log_rbac('Announcement retry queued', $admin, ['announcement_id' => $announcement->id, 'delivery_id' => $delivery->id]);

        return back()->with('success', 'Delivery queued for retry.');
    }

    private function form(Announcement $announcement): View
    {
        return view('admin.announcements.form', [
            'announcement' => $announcement,
            'types' => AnnouncementType::orderBy('id')->get(),
            'programs' => Program::orderBy('name')->orderBy('degree_level')->get(['id', 'name', 'degree_level']),
        ]);
    }

    private function searchTerm(Request $request): string
    {
        $term = $request->query('search');

        return is_string($term) ? ltrim(trim(mb_substr($term, 0, 100)), '@') : '';
    }

    /** @param Builder<User> $users */
    private function searchUsers(Builder $users, string $search): void
    {
        foreach (explode(' ', $search) as $word) {
            if ($word === '') {
                continue;
            }
            $term = "%{$word}%";
            $users->where(fn (Builder $user) => $user->whereLike('first_name', $term)
                ->orWhereLike('last_name', $term)
                ->orWhereLike('username', $term)
                ->orWhereHas('program', fn (Builder $program) => $program->whereLike('name', $term)));
        }
    }

    private function backgroundQueueAvailable(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $driver && ! in_array($driver, ['sync', 'null', 'deferred', 'background'], true);
    }

    /** @param list<int> $deliveryIds */
    private function dispatchDeliveries(array $deliveryIds): bool
    {
        try {
            foreach ($deliveryIds as $index => $id) {
                SendAnnouncementDelivery::dispatch($id)->delay(1 + intdiv($index, SendAnnouncementDelivery::MESSAGES_PER_SECOND));
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canManageUsers(), 403);

        return $user;
    }

    /** @return array<string, mixed> */
    private function fields(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:4096'],
            'announcement_type_id' => ['required', 'integer', 'exists:announcement_types,id'],
            'audience_mode' => ['required', Rule::in(array_keys(Announcement::AUDIENCES))],
            'languages' => ['nullable', 'array'],
            'languages.*' => ['distinct', Rule::in(array_keys(Announcement::LANGUAGES))],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['bail', 'integer', 'distinct', 'exists:programs,id'],
            'without_program' => ['sometimes', 'boolean'],
            'submissions' => ['nullable', Rule::in(['any', 'submitted', 'none'])],
            'minimum_submissions' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'joined_before' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'include_menu_button' => ['sometimes', 'boolean'],
            'button_action' => ['nullable', Rule::in(['menu', 'link'])],
            'button_text' => ['nullable', 'string', 'max:64'],
            'button_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
        ]);

        $type = AnnouncementType::findOrFail($data['announcement_type_id']);
        $includeButton = $type->requires_link || $request->boolean('include_menu_button');
        $linkButton = $includeButton && ($type->requires_link || ($data['button_action'] ?? 'menu') === 'link');
        if ($linkButton) {
            $request->validate(['button_text' => 'required', 'button_url' => 'required']);
        }

        $useFilters = $data['audience_mode'] === Announcement::STUDENTS;
        $submissions = $data['submissions'] ?? 'any';

        return [
            'title' => $data['title'],
            'message' => $data['message'],
            'announcement_type_id' => $type->id,
            'audience_mode' => $data['audience_mode'],
            'languages' => $useFilters ? array_values($data['languages'] ?? []) : [],
            'program_ids' => $useFilters ? array_map('intval', array_values($data['program_ids'] ?? [])) : [],
            'without_program' => $useFilters && $request->boolean('without_program'),
            'without_submissions' => $useFilters && $submissions === 'none',
            'minimum_submissions' => $useFilters && $submissions === 'submitted' ? max(1, (int) ($data['minimum_submissions'] ?? 1)) : 0,
            'joined_before' => $useFilters ? ($data['joined_before'] ?? null) : null,
            'include_menu_button' => $includeButton,
            'button_text' => $includeButton ? ($data['button_text'] ?? null) : null,
            'button_url' => $linkButton ? $data['button_url'] : null,
        ];
    }
}
