<?php

namespace Tests\Feature;

use App\Jobs\SendAnnouncementDelivery;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\AnnouncementType;
use App\Models\Course;
use App\Models\Program;
use App\Models\ResourceType;
use App\Models\User;
use App\Services\TelegramService;
use App\Telegram\TelegramUpdateDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('announcements')]
class AnnouncementAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database', 'telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
    }

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', $this->app->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    public function test_admins_can_manage_drafts_without_querying_the_audience(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        DB::enableQueryLog();

        try {
            $this->get(route('admin.announcements.create'))->assertOk()->assertSee('Filtered students');
            $this->post(route('admin.announcements.store'), [
                'title' => 'Onboarding update',
                'message' => 'The menu is available.',
                'announcement_type_id' => $this->typeId(),
                'audience_mode' => Announcement::STUDENTS,
                'languages' => ['fa'],
                'without_program' => 1,
                'submissions' => 'submitted',
                'minimum_submissions' => 2,
            ])->assertRedirect();
            $draft = Announcement::firstOrFail();

            $this->get(route('admin.announcements.index'))->assertOk()->assertSee('Onboarding update');
            $this->get(route('admin.announcements.edit', $draft))->assertOk()->assertSee('Edit announcement');
            $this->get(route('admin.announcements.show', $draft))->assertOk()->assertSee('Review recipients');
            $this->put(route('admin.announcements.update', $draft), [
                'title' => 'Updated message',
                'message' => 'View the updated menu.',
                'announcement_type_id' => $this->typeId(),
                'audience_mode' => Announcement::STUDENTS,
                'languages' => ['en', 'it'],
            ])->assertRedirect(route('admin.announcements.show', $draft));
            $this->assertSame(['en', 'it'], $draft->refresh()->languages);
            $this->delete(route('admin.announcements.destroy', $draft))->assertRedirect(route('admin.announcements.index'));

            $queries = array_column(DB::getQueryLog(), 'query');
            $this->assertFalse(collect($queries)->contains(fn (string $query) => str_contains($query, 'submitted_by') || str_contains($query, 'preferred_language')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertModelMissing($draft);
    }

    public function test_draft_validation_rejects_invalid_content_and_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));

        $this->post(route('admin.announcements.store'), [
            'title' => '',
            'message' => str_repeat('x', 4097),
            'announcement_type_id' => 99999,
            'audience_mode' => 'unknown',
            'languages' => ['de', 'en', 'en'],
            'program_ids' => [99999],
            'minimum_submissions' => -1,
            'joined_before' => 'tomorrow',
        ])->assertSessionHasErrors(['title', 'message', 'announcement_type_id', 'audience_mode', 'languages.0', 'languages.1', 'program_ids.0', 'minimum_submissions', 'joined_before']);

        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_announcement_list_renders_links_when_it_has_multiple_pages(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $oldest = $this->announcement(['title' => 'Announcement on page two']);
        for ($index = 0; $index < 20; $index++) {
            $this->announcement();
        }

        $this->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSee('rel="next"', false)
            ->assertDontSee($oldest->title);
        $this->get(route('admin.announcements.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('rel="prev"', false)
            ->assertSee($oldest->title);
    }

    public function test_announcement_deliveries_render_links_when_they_have_multiple_pages(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement();
        User::factory()->count(30)->create(['role' => User::ROLE_STUDENT]);
        $last = $this->student(['username' => 'recipient_on_page_two']);

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        $this->get(route('admin.announcements.show', ['announcement' => $announcement, 'page' => 2]))
            ->assertOk()->assertSee('Reviewed recipients')->assertSee($last->username);
        $this->queueReviewed($announcement)->assertSessionHas('success');
        $this->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertSee('rel="next"', false)
            ->assertDontSee($last->username);
        $this->get(route('admin.announcements.show', ['announcement' => $announcement, 'page' => 2]))
            ->assertOk()
            ->assertSee('rel="prev"', false)
            ->assertSee($last->username);
        Http::assertNothingSent();
    }

    public function test_review_resolves_combined_student_filters_and_queue_uses_that_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement([
            'audience_mode' => Announcement::STUDENTS,
            'languages' => ['fa', 'it'],
            'without_program' => true,
            'minimum_submissions' => 2,
            'joined_before' => '2026-11-10T00:00',
        ]);

        $persian = $this->student();
        $italian = $this->student(['preferred_language' => 'it']);
        $program = Program::create(['name' => 'Computer Engineering', 'degree_level' => 'BSc']);
        $excluded = [
            $this->student(['preferred_language' => 'en']),
            $this->student(['program_id' => $program->id]),
            $this->student(['created_at' => '2026-11-10 00:00:00']),
            $this->student(['telegram_user_id' => null]),
            $this->student(['is_blocked' => true]),
            $this->student(['role' => User::ROLE_MODERATOR]),
            $this->student(['role' => User::ROLE_VIP]),
        ];
        foreach ([$persian, $italian, ...$excluded] as $user) {
            $this->addSubmission($user, 1);
            $this->addSubmission($user, 1);
        }
        $oneSubmission = $this->student();
        $this->addSubmission($oneSubmission, 2);
        $this->addSubmission($oneSubmission, 0);

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        Queue::assertNothingPushed();
        $lateStudent = $this->student();
        $this->addSubmission($lateStudent, 1);
        $this->addSubmission($lateStudent, 1);
        $this->queueReviewed($announcement)->assertSessionHas('success');

        $this->assertSame([$persian->id, $italian->id], $announcement->deliveries()->orderBy('user_id')->pluck('user_id')->all());
        Queue::assertPushed(SendAnnouncementDelivery::class, 2);
        Http::assertNothingSent();
        $this->get(route('admin.announcements.show', $announcement))->assertOk()->assertSee('2 recipients');
        $this->put(route('admin.announcements.update', $announcement), ['title' => 'Changed', 'message' => 'Changed'])->assertConflict();
        $this->delete(route('admin.announcements.destroy', $announcement))->assertConflict();

        $this->post(route('admin.announcements.queue', $announcement));
        $this->assertSame(2, $announcement->deliveries()->count());
    }

    public function test_review_keeps_an_announcement_editable_when_nobody_matches(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement(['audience_mode' => Announcement::STUDENTS, 'minimum_submissions' => 1]);
        $this->student();

        $this->reviewRecipients($announcement)->assertSessionHas('info');

        $this->assertNull($announcement->queued_at);
        $this->assertNull($announcement->review_token);
        Queue::assertNothingPushed();
    }

    public function test_filtered_audiences_require_filters_and_every_send_requires_a_review(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $this->student();
        $draft = $this->announcement(['audience_mode' => Announcement::STUDENTS]);

        $this->post(route('admin.announcements.review', $draft))->assertSessionHasErrors('audience');
        $this->queueReviewed($draft)->assertSessionHasErrors('audience');

        $this->assertNull($draft->refresh()->queued_at);
        $this->assertSame(0, $draft->deliveries()->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_review_combines_multiple_majors_and_unassigned_with_language_and_no_files(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $engineering = Program::create(['name' => 'Computer Engineering', 'degree_level' => 'BSc']);
        $math = Program::create(['name' => 'Mathematics', 'degree_level' => 'BSc']);
        $physics = Program::create(['name' => 'Physics', 'degree_level' => 'BSc']);
        $this->post(route('admin.announcements.store'), [
            'title' => 'First submission',
            'message' => 'You can share your notes using the bot.',
            'announcement_type_id' => $this->typeId(),
            'audience_mode' => Announcement::STUDENTS,
            'languages' => ['fa'],
            'program_ids' => [(string) $engineering->id, (string) $math->id],
            'without_program' => true,
            'submissions' => 'none',
        ])->assertSessionHasNoErrors();
        $draft = Announcement::firstOrFail();
        $engineer = $this->student(['program_id' => $engineering->id]);
        $mathematician = $this->student(['program_id' => $math->id]);
        $unassigned = $this->student();
        $withFiles = $this->student(['program_id' => $engineering->id]);
        $this->addSubmission($withFiles, 1);
        $this->addSubmission($mathematician, 0);
        $this->student(['program_id' => $physics->id]);
        $this->student(['program_id' => $math->id, 'preferred_language' => 'it']);

        $this->reviewRecipients($draft)->assertSessionHasNoErrors();

        $this->assertTrue($draft->without_submissions);
        $this->assertSame([$engineering->id, $math->id], $draft->program_ids);
        $this->assertSame([$engineer->id, $mathematician->id, $unassigned->id], $draft->deliveries()->orderBy('user_id')->pluck('user_id')->all());
    }

    public function test_clearing_languages_includes_students_without_a_preference_in_the_selected_major(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $bachelor = Program::create(['name' => 'Computer Engineering', 'degree_level' => 'BSc']);
        $master = Program::create(['name' => 'Computer Engineering', 'degree_level' => 'MSc']);
        $recipients = User::factory()->count(2)->create([
            'role' => User::ROLE_STUDENT,
            'program_id' => $bachelor->id,
            'preferred_language' => null,
        ]);
        $this->student(['program_id' => $master->id, 'preferred_language' => null]);
        $draft = $this->announcement([
            'audience_mode' => Announcement::STUDENTS,
            'program_ids' => [$bachelor->id],
            'languages' => ['en'],
        ]);

        $this->reviewRecipients($draft)->assertSessionHas('info');
        $this->assertSame(0, $draft->deliveries()->count());
        $this->get(route('admin.announcements.edit', $draft))->assertOk()->assertSee('Leave all languages unchecked');

        $this->put(route('admin.announcements.update', $draft), [
            'title' => $draft->title,
            'message' => $draft->message,
            'announcement_type_id' => $draft->announcement_type_id,
            'audience_mode' => Announcement::STUDENTS,
            'program_ids' => [$bachelor->id],
        ])->assertSessionHasNoErrors();
        $this->reviewRecipients($draft)->assertSessionHasNoErrors();

        $this->assertSame([], $draft->languages);
        $this->assertSame($recipients->modelKeys(), $draft->deliveries()->orderBy('user_id')->pluck('user_id')->all());
        $this->get(route('admin.announcements.show', $draft))->assertOk()->assertSee('Send to 2 recipients');
    }

    public function test_selected_users_are_searchable_and_changes_require_a_new_review(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $program = Program::create(['name' => 'Energy Engineering', 'degree_level' => 'BSc']);
        $first = $this->student(['first_name' => 'Leila', 'last_name' => 'Rosati', 'username' => 'leilar', 'program_id' => $program->id]);
        $second = $this->student(['username' => 'reply_alex']);
        $blocked = $this->student(['program_id' => $program->id, 'is_blocked' => true]);
        $draft = $this->announcement(['audience_mode' => Announcement::SELECTED_USERS, 'announcement_type_id' => $this->typeId('personal')]);
        $picker = route('admin.announcements.select-users', $draft);
        $select = route('admin.announcements.select-user', $draft);

        $this->get($picker.'?search=Leila+Rosati')->assertOk()->assertSee('@leilar')->assertDontSee('@reply_alex');
        $this->get($picker.'?search=Energy')->assertOk()->assertSee('@leilar')->assertDontSee('@'.$blocked->username);
        $this->get($picker.'?search=%40reply_alex')->assertOk()->assertSee('@reply_alex')->assertDontSee('@leilar');
        $this->post($select, ['user_id' => $blocked->id, 'selected' => true])->assertNotFound();
        $this->post($select, ['user_id' => $first->id, 'selected' => true])->assertRedirect();
        $this->post($select, ['user_id' => $first->id, 'selected' => true])->assertRedirect();
        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $firstToken = $draft->review_token;
        $this->assertSame([$first->id], $draft->deliveries()->pluck('user_id')->all());
        $this->get(route('admin.announcements.show', ['announcement' => $draft, 'search' => 'Energy']))
            ->assertOk()->assertSee('Send to 1 recipient')->assertSee('@leilar')->assertDontSee('@reply_alex');

        $this->put(route('admin.announcements.update', $draft), [
            'title' => 'Updated personal announcement',
            'message' => 'Updated message',
            'announcement_type_id' => $this->typeId('personal'),
            'audience_mode' => Announcement::SELECTED_USERS,
        ])->assertSessionHasNoErrors();
        $this->assertNull($draft->refresh()->review_token);
        $this->assertSame([$first->id], $draft->deliveries()->pluck('user_id')->all());
        $this->post(route('admin.announcements.queue', $draft), ['review_token' => $firstToken])->assertSessionHasErrors('audience');
        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $secondToken = $draft->review_token;
        $this->post($select, ['user_id' => $second->id, 'selected' => true])->assertRedirect();
        $this->post($select, ['user_id' => $first->id, 'selected' => false])->assertRedirect();
        $this->post(route('admin.announcements.queue', $draft), ['review_token' => $secondToken])->assertSessionHasErrors('audience');
        Queue::assertNothingPushed();

        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $this->queueReviewed($draft)->assertSessionHas('success');
        $delivery = $draft->deliveries()->sole();
        $this->assertSame($second->id, $delivery->user_id);
        Queue::assertPushed(SendAnnouncementDelivery::class, 1);
        Queue::assertPushed(SendAnnouncementDelivery::class, fn (SendAnnouncementDelivery $job) => $job->deliveryId === $delivery->id);
    }

    public function test_admin_audience_excludes_the_admin_who_reviews_and_sends(): void
    {
        Queue::fake();
        $first = User::factory()->create(['role' => User::ROLE_ADMIN, 'username' => 'first_admin']);
        $second = User::factory()->create(['role' => User::ROLE_ADMIN, 'username' => 'second_admin']);
        $third = User::factory()->create(['role' => User::ROLE_ADMIN]);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'telegram_user_id' => null]);
        User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->student();
        $draft = $this->announcement(['audience_mode' => Announcement::ADMINS]);

        $this->actingAs($first);
        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $oldToken = $draft->review_token;
        $this->assertSame([$second->id, $third->id], $draft->deliveries()->orderBy('user_id')->pluck('user_id')->all());
        $this->actingAs($second);
        $this->get(route('admin.announcements.show', $draft))->assertOk()->assertDontSee('Send to 2 recipients');
        $this->queueReviewed($draft)->assertSessionHasErrors('audience');
        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $this->post(route('admin.announcements.queue', $draft), ['review_token' => $oldToken])->assertSessionHasErrors('audience');
        $this->queueReviewed($draft)->assertSessionHas('success');

        $this->assertSame([$first->id, $third->id], $draft->deliveries()->orderBy('user_id')->pluck('user_id')->all());
        Queue::assertPushed(SendAnnouncementDelivery::class, 2);
    }

    public function test_promotion_requires_a_labeled_web_link_and_test_send_uses_it(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin);
        Http::fake(['*/sendMessage' => Http::response(['ok' => true])]);
        $store = route('admin.announcements.store');
        $fields = [
            'title' => 'Open day',
            'message' => 'See the open day schedule.',
            'announcement_type_id' => $this->typeId('promotion'),
            'audience_mode' => Announcement::ALL_STUDENTS,
        ];

        $this->post($store, $fields)->assertSessionHasErrors(['button_url', 'button_text']);
        $this->post($store, $fields + ['button_text' => 'See schedule', 'button_url' => 'tg://resolve?domain=test'])->assertSessionHasErrors('button_url');
        $this->post($store, $fields + ['button_text' => 'See schedule', 'button_url' => 'https://example.com/schedule'])->assertSessionHasNoErrors();
        $draft = Announcement::firstOrFail();
        $this->get(route('admin.announcements.show', $draft))->assertOk()->assertSee('Promotion / Ad')->assertSee('See schedule');
        $this->post(route('admin.announcements.test', $draft))->assertSessionHas('success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $admin->telegram_user_id
            && $request['reply_markup']['inline_keyboard'][0][0] === ['text' => 'See schedule', 'url' => 'https://example.com/schedule']);
    }

    #[DataProvider('announcementTypes')]
    public function test_each_announcement_type_can_be_reviewed_and_delivered(
        string $code,
        string $name,
        string $audience,
        array $buttonFields,
        ?array $expectedButton,
    ): void {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $recipient = $this->student();
        $type = AnnouncementType::where('code', $code)->firstOrFail();
        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

        $this->get(route('admin.announcements.create'))->assertOk()->assertSee($name);
        $this->assertSame($audience, $type->default_audience);
        $this->post(route('admin.announcements.store'), $buttonFields + [
            'announcement_type_id' => $type->id,
            'audience_mode' => $audience,
            'title' => $name.' draft',
            'message' => 'A test for '.$name,
            'languages' => ['fa'],
        ])->assertSessionHasNoErrors();
        $draft = Announcement::firstOrFail();
        $this->assertTrue($draft->type->is($type));

        if ($audience === Announcement::SELECTED_USERS) {
            $this->post(route('admin.announcements.select-user', $draft), ['user_id' => $recipient->id, 'selected' => true])->assertRedirect();
        }

        $this->reviewRecipients($draft)->assertSessionHasNoErrors();
        $this->get(route('admin.announcements.show', $draft))->assertOk()->assertSee('Send to 1 recipient');
        $this->queueReviewed($draft)->assertSessionHas('success');
        Http::assertNothingSent();

        $this->travel(1)->seconds();
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $job->fire();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $recipient->telegram_user_id
            && $request['text'] === 'A test for '.$name
            && ($request['reply_markup']['inline_keyboard'][0][0] ?? null) === $expectedButton);
        $this->assertSame(AnnouncementDelivery::SENT, $draft->deliveries()->sole()->status);
    }

    public static function announcementTypes(): array
    {
        return [
            'general without a button' => ['general', 'General', Announcement::STUDENTS, [], null],
            'birthday with a menu button' => [
                'birthday', 'Birthday', Announcement::SELECTED_USERS,
                ['include_menu_button' => true, 'button_text' => 'Celebrate'],
                ['text' => 'Celebrate', 'callback_data' => 'open_main_menu'],
            ],
            'promotion with its required link' => [
                'promotion', 'Promotion / Ad', Announcement::STUDENTS,
                ['button_text' => 'Open event', 'button_url' => 'https://example.com/event'],
                ['text' => 'Open event', 'url' => 'https://example.com/event'],
            ],
            'personal with an optional link' => [
                'personal', 'Personal', Announcement::SELECTED_USERS,
                ['include_menu_button' => true, 'button_action' => 'link', 'button_text' => 'Read more', 'button_url' => 'https://example.com/details'],
                ['text' => 'Read more', 'url' => 'https://example.com/details'],
            ],
        ];
    }

    #[DataProvider('languageAudiences')]
    public function test_no_major_filter_includes_unset_languages_when_no_language_filter_is_selected(array $languages, array $expected): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement(['audience_mode' => Announcement::STUDENTS, 'languages' => $languages, 'without_program' => true]);
        $students = [
            'en' => $this->student(['preferred_language' => 'en']),
            'it' => $this->student(['preferred_language' => 'it']),
            'fa' => $this->student(['preferred_language' => 'fa']),
            'unset' => $this->student(['preferred_language' => null]),
        ];

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        $this->queueReviewed($announcement)->assertSessionHas('success');

        $expectedIds = array_map(fn (string $language) => $students[$language]->id, $expected);
        $this->assertSame($expectedIds, $announcement->deliveries()->orderBy('user_id')->pluck('user_id')->all());
        Queue::assertPushed(SendAnnouncementDelivery::class, count($expectedIds));
        Http::assertNothingSent();
    }

    public static function languageAudiences(): array
    {
        return [
            'any language' => [[], ['en', 'it', 'fa', 'unset']],
            'English' => [['en'], ['en']],
            'Italian' => [['it'], ['it']],
            'Persian' => [['fa'], ['fa']],
        ];
    }

    public function test_queue_stages_all_recipients_across_insert_chunks(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement();
        User::factory()->count(201)->create(['role' => User::ROLE_STUDENT]);

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        $this->queueReviewed($announcement)->assertSessionHas('success');

        $this->assertSame(201, $announcement->deliveries()->count());
        Queue::assertPushed(SendAnnouncementDelivery::class, 201);
        $jobs = Queue::pushed(SendAnnouncementDelivery::class);
        $this->assertSame(1, $jobs->first()->delay);
        $this->assertGreaterThan(1, $jobs->last()->delay);
        Http::assertNothingSent();
    }

    public function test_one_hundred_announcements_queued_in_one_second_drain_without_a_telegram_burst(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        $recipients = User::factory()->count(100)->create(['role' => User::ROLE_STUDENT]);
        $drafts = $recipients->map(function (User $recipient): Announcement {
            $draft = $this->announcement(['audience_mode' => Announcement::SELECTED_USERS]);
            $draft->deliveries()->create(['user_id' => $recipient->id, 'status' => AnnouncementDelivery::SELECTED]);
            $this->reviewRecipients($draft)->assertSessionHasNoErrors();

            return $draft;
        });

        $queuedAt = now()->startOfSecond();
        $this->travelTo($queuedAt);
        foreach ($drafts as $draft) {
            $this->queueReviewed($draft)->assertSessionHas('success');
        }

        $this->assertDatabaseCount('jobs', 100);
        $this->assertSame([$queuedAt->getTimestamp() + 1], DB::table('jobs')->distinct()->pluck('available_at')->all());
        Http::assertNothingSent();

        $queue = Queue::connection('database');
        $worker = app('queue.worker');
        $options = new WorkerOptions;
        $secondsToDrain = (int) ceil(100 / SendAnnouncementDelivery::MESSAGES_PER_SECOND);
        for ($second = 0; $second < $secondsToDrain; $second++) {
            $this->travel(1)->seconds();
            $before = Http::recorded()->count();
            while (($job = $queue->pop()) !== null) {
                $worker->process('database', $job, $options);
            }
            $this->assertLessThanOrEqual(SendAnnouncementDelivery::MESSAGES_PER_SECOND, Http::recorded()->count() - $before);
        }

        Http::assertSentCount(100);
        $this->assertEqualsCanonicalizing($recipients->pluck('telegram_user_id')->all(), Http::recorded()->map(fn (array $exchange) => $exchange[0]['chat_id'])->all());
        $this->assertSame(100, AnnouncementDelivery::where('status', AnnouncementDelivery::SENT)->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_announcements_to_the_same_chat_are_spaced_apart(): void
    {
        $this->travelTo(now()->startOfSecond());
        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        $recipient = $this->student();
        $first = $this->announcement(['queued_at' => now()])->deliveries()->create(['user_id' => $recipient->id]);
        $second = $this->announcement(['queued_at' => now()])->deliveries()->create(['user_id' => $recipient->id]);
        $telegram = app(TelegramService::class);

        (new SendAnnouncementDelivery($first->id))->handle($telegram);
        $job = (new SendAnnouncementDelivery($second->id))->withFakeQueueInteractions();
        $job->handle($telegram);
        $job->assertReleased(1);
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $job->handle($telegram);
        Http::assertSentCount(2);
        $this->assertSame(AnnouncementDelivery::SENT, $second->refresh()->status);
    }

    public function test_queue_keeps_the_draft_when_only_a_synchronous_driver_is_available(): void
    {
        config(['queue.default' => 'sync']);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $announcement = $this->announcement();
        $this->student();

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        $this->queueReviewed($announcement)->assertSessionHas('error');

        $this->assertNull($announcement->refresh()->queued_at);
        $this->assertSame([AnnouncementDelivery::SELECTED], $announcement->deliveries()->pluck('status')->all());
        Http::assertNothingSent();
    }

    public function test_worker_delivers_later_and_resume_skips_sent_or_newly_ineligible_students(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        $announcement = $this->announcement(['audience_mode' => Announcement::STUDENTS, 'without_program' => true, 'message' => 'Hello <student> & welcome.']);
        $recipient = $this->student();
        $changed = $this->student();
        $pending = $this->student();

        $this->reviewRecipients($announcement)->assertSessionHasNoErrors();
        $this->queueReviewed($announcement)->assertSessionHas('success');
        Http::assertNothingSent();
        $this->assertDatabaseCount('jobs', 3);

        $program = Program::create(['name' => 'Computer Engineering', 'degree_level' => 'BSc']);
        $changed->update(['program_id' => $program->id]);
        $this->travel(2)->seconds();
        $queue = Queue::connection('database');
        for ($index = 0; $index < 2; $index++) {
            $job = $queue->pop();
            $this->assertNotNull($job);
            $job->fire();
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $recipient->telegram_user_id
            && $request['text'] === 'Hello &lt;student&gt; &amp; welcome.'
            && $request['reply_markup']['inline_keyboard'][0][0]['text'] === __('bot.menu.open_menu', [], 'fa')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'open_main_menu');
        $this->assertDatabaseHas('announcement_deliveries', [
            'user_id' => $recipient->id,
            'status' => AnnouncementDelivery::SENT,
            'telegram_message_id' => 42,
        ]);
        $this->assertDatabaseHas('announcement_deliveries', ['user_id' => $changed->id, 'status' => AnnouncementDelivery::SKIPPED]);

        $lostJob = $queue->pop();
        $this->assertNotNull($lostJob);
        $lostJob->delete();
        $newStudent = $this->student();

        $this->post(route('admin.announcements.queue', $announcement))->assertSessionHas('success');
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(2)->seconds();
        $resumedJob = $queue->pop();
        $this->assertNotNull($resumedJob);
        $resumedJob->fire();
        $this->assertDatabaseHas('announcement_deliveries', ['user_id' => $pending->id, 'status' => AnnouncementDelivery::SENT]);
        $this->assertDatabaseMissing('announcement_deliveries', ['user_id' => $newStudent->id]);

        $this->post(route('admin.announcements.queue', $announcement))->assertSessionHas('info');
        $sent = $announcement->deliveries()->where('user_id', $recipient->id)->firstOrFail();
        (new SendAnnouncementDelivery($sent->id))->handle(app(TelegramService::class));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_telegram_rate_limits_wait_and_ambiguous_requests_are_held(): void
    {
        Http::fake(['*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 15]], 429)
            ->push(['ok' => false], 503)]);
        $announcement = $this->announcement(['queued_at' => now()]);
        $recipient = $this->student();
        $delivery = $announcement->deliveries()->make();
        $delivery->user()->associate($recipient);
        $delivery->save();

        $job = (new SendAnnouncementDelivery($delivery->id))->withFakeQueueInteractions();
        $telegram = app(TelegramService::class);
        $job->handle($telegram);
        $job->assertReleased(15);
        $this->assertSame(AnnouncementDelivery::PENDING, $delivery->refresh()->status);

        (new SendAnnouncementDelivery($delivery->id))->handle($telegram);
        Http::assertSentCount(1);
        $this->travel(15)->seconds();
        $job->handle($telegram);
        $this->assertSame(AnnouncementDelivery::UNCONFIRMED, $delivery->refresh()->status);
        $job->handle($telegram);
        Http::assertSentCount(2);
    }

    public function test_definitive_telegram_rejection_is_recorded_without_resending(): void
    {
        Http::fake(['*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403], 403)]);
        $announcement = $this->announcement(['include_menu_button' => false, 'queued_at' => now()]);
        $delivery = $announcement->deliveries()->make();
        $delivery->user()->associate($this->student());
        $delivery->save();

        $telegram = app(TelegramService::class);
        (new SendAnnouncementDelivery($delivery->id))->handle($telegram);
        (new SendAnnouncementDelivery($delivery->id))->handle($telegram);

        $this->assertDatabaseHas('announcement_deliveries', [
            'id' => $delivery->id,
            'status' => AnnouncementDelivery::FAILED,
            'telegram_error_code' => 403,
        ]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => ! isset($request['reply_markup']));
    }

    public function test_manual_retry_queues_only_one_confirmed_failure(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Queue::fake();
        $announcement = $this->announcement(['queued_at' => now()]);
        $failedUser = $this->student();
        $failed = $announcement->deliveries()->create([
            'user_id' => $failedUser->id,
            'status' => AnnouncementDelivery::FAILED,
            'telegram_error_code' => 403,
        ]);
        $otherFailed = $announcement->deliveries()->create(['user_id' => $this->student()->id, 'status' => AnnouncementDelivery::FAILED]);
        $unconfirmed = $announcement->deliveries()->create(['user_id' => $this->student()->id, 'status' => AnnouncementDelivery::UNCONFIRMED]);
        $sent = $announcement->deliveries()->create(['user_id' => $this->student()->id, 'status' => AnnouncementDelivery::SENT]);

        $this->get(route('admin.announcements.show', $announcement))->assertOk()->assertSee('Retry delivery')->assertSee('Unconfirmed');
        $this->post(route('admin.announcements.retry', [$this->announcement(['queued_at' => now()]), $failed]))->assertNotFound();
        $this->post(route('admin.announcements.retry', [$announcement, $unconfirmed]))->assertSessionHas('info');
        $this->post(route('admin.announcements.retry', [$announcement, $sent]))->assertSessionHas('info');
        Queue::assertNothingPushed();

        $retry = route('admin.announcements.retry', [$announcement, $failed]);
        $this->post($retry)->assertSessionHas('success');
        $this->post($retry)->assertSessionHas('info');
        $this->assertSame(AnnouncementDelivery::PENDING, $failed->refresh()->status);
        $this->assertNull($failed->telegram_error_code);
        $this->assertSame(AnnouncementDelivery::FAILED, $otherFailed->refresh()->status);
        $this->assertSame(AnnouncementDelivery::SENT, $sent->refresh()->status);
        $this->assertSame(AnnouncementDelivery::UNCONFIRMED, $unconfirmed->refresh()->status);
        Queue::assertPushed(SendAnnouncementDelivery::class, 1);
        Http::assertNothingSent();

        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 73]])]);
        Queue::pushed(SendAnnouncementDelivery::class)->sole()->handle(app(TelegramService::class));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $failedUser->telegram_user_id);
        $this->assertSame(AnnouncementDelivery::SENT, $failed->refresh()->status);
    }

    public function test_test_send_reaches_only_the_admin_and_students_can_open_the_menu(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $student = $this->student();
        $draft = $this->announcement();
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->actingAs($admin)->post(route('admin.announcements.test', $draft))->assertSessionHas('success');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $admin->telegram_user_id);
        $this->assertNull($draft->refresh()->queued_at);

        app(TelegramUpdateDispatcher::class)->dispatch([
            'callback_query' => [
                'id' => 'open-menu',
                'from' => ['id' => $student->telegram_user_id, 'first_name' => $student->first_name],
                'message' => ['chat' => ['id' => $student->telegram_user_id, 'type' => 'private'], 'message_id' => 10],
                'data' => 'open_main_menu',
            ],
        ]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === $student->telegram_user_id
            && isset($request['reply_markup']['keyboard']));
    }

    public function test_other_staff_cannot_manage_or_send_announcements(): void
    {
        Queue::fake();
        $draft = $this->announcement();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MODERATOR]));

        $this->get(route('admin.announcements.index'))->assertForbidden();
        $this->post(route('admin.announcements.store'), ['title' => 'Unauthorized', 'message' => 'No'])->assertForbidden();
        $this->put(route('admin.announcements.update', $draft), ['title' => 'Unauthorized', 'message' => 'No'])->assertForbidden();
        $this->delete(route('admin.announcements.destroy', $draft))->assertForbidden();
        $this->get(route('admin.announcements.select-users', $draft))->assertForbidden();
        $this->post(route('admin.announcements.select-user', $draft))->assertForbidden();
        $this->post(route('admin.announcements.review', $draft))->assertForbidden();
        $this->post(route('admin.announcements.queue', $draft))->assertForbidden();
        $this->post(route('admin.announcements.test', $draft))->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_admin_without_a_telegram_account_cannot_test_send(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'telegram_user_id' => null]));
        $draft = $this->announcement();

        $this->get(route('admin.announcements.show', $draft))->assertOk()->assertDontSee('Send test to my Telegram');
        $this->post(route('admin.announcements.test', $draft))->assertUnprocessable();

        Http::assertNothingSent();
    }

    private function typeId(string $code = 'general'): int
    {
        return AnnouncementType::where('code', $code)->firstOrFail()->id;
    }

    private function reviewRecipients(Announcement $draft): TestResponse
    {
        $response = $this->post(route('admin.announcements.review', $draft))->assertRedirect(route('admin.announcements.show', $draft));
        $draft->refresh();

        return $response;
    }

    private function queueReviewed(Announcement $draft): TestResponse
    {
        return $this->post(route('admin.announcements.queue', $draft), ['review_token' => $draft->review_token]);
    }

    private function announcement(array $changes = []): Announcement
    {
        return Announcement::create($changes + [
            'title' => 'Test message',
            'message' => 'The bot is ready.',
            'announcement_type_id' => $this->typeId(),
            'audience_mode' => Announcement::ALL_STUDENTS,
            'languages' => [],
        ])->refresh();
    }

    private function student(array $changes = []): User
    {
        return User::factory()->create($changes + [
            'role' => User::ROLE_STUDENT,
            'preferred_language' => 'fa',
            'created_at' => '2026-11-09 15:00:00',
        ])->refresh();
    }

    private function addSubmission(User $student, int $fileCount): void
    {
        $course = Course::firstOrCreate(['course_code' => 'CS101'], ['name' => 'Computer Science']);
        $type = ResourceType::firstOrCreate(['code' => 'notes'], ['display_name' => 'Notes']);
        $submission = $student->submittedResources()->create([
            'course_id' => $course->id,
            'resource_type_id' => $type->id,
            'title' => 'Student notes',
        ]);

        for ($index = 0; $index < $fileCount; $index++) {
            $submission->files()->create([
                'original_filename' => "notes-{$index}.pdf",
                'mime_type' => 'application/pdf',
                'size_bytes' => 1024,
                'sha256' => hash('sha256', (string) $index),
            ]);
        }
    }
}
