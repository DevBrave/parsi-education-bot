<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $title
 * @property string $message
 * @property int|null $announcement_type_id
 * @property string $audience_mode
 * @property list<string> $languages
 * @property list<int>|null $program_ids
 * @property bool $without_program
 * @property bool $without_submissions
 * @property int $minimum_submissions
 * @property Carbon|null $joined_before
 * @property bool $include_menu_button
 * @property string|null $button_text
 * @property string|null $button_url
 * @property string|null $review_token
 * @property int|null $reviewed_by
 * @property Carbon|null $queued_at
 */
#[Fillable([
    'created_by',
    'title',
    'message',
    'announcement_type_id',
    'audience_mode',
    'languages',
    'program_ids',
    'without_program',
    'without_submissions',
    'minimum_submissions',
    'joined_before',
    'include_menu_button',
    'button_text',
    'button_url',
    'review_token',
    'reviewed_by',
    'queued_at',
])]
class Announcement extends Model
{
    public const LANGUAGES = ['fa' => 'Persian (Farsi)', 'it' => 'Italian', 'en' => 'English'];

    public const STUDENTS = 'students';

    public const SELECTED_USERS = 'selected';

    public const ADMINS = 'admins';

    public const ALL_STUDENTS = 'all_students';

    public const AUDIENCES = [
        self::STUDENTS => 'Filtered students',
        self::SELECTED_USERS => 'Selected users',
        self::ADMINS => 'Admins except the sender',
        self::ALL_STUDENTS => 'All students',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'program_ids' => 'array',
            'without_program' => 'boolean',
            'without_submissions' => 'boolean',
            'minimum_submissions' => 'integer',
            'joined_before' => 'datetime',
            'include_menu_button' => 'boolean',
            'reviewed_by' => 'integer',
            'queued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AnnouncementType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(AnnouncementType::class, 'announcement_type_id');
    }

    /** @return HasMany<AnnouncementDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(AnnouncementDelivery::class);
    }

    /** @return Builder<User> */
    public static function reachableUsers(): Builder
    {
        return User::query()
            ->where('telegram_user_id', '>', 0)
            ->where('is_blocked', false);
    }

    public function hasStudentFilters(): bool
    {
        return ! empty($this->languages)
            || ! empty($this->program_ids)
            || $this->without_program
            || $this->without_submissions
            || $this->minimum_submissions > 0
            || $this->joined_before !== null;
    }

    /** @return Builder<User> */
    public function matchingRecipients(?int $senderId = null): Builder
    {
        $query = self::reachableUsers();

        if ($this->audience_mode === self::SELECTED_USERS) {
            return $query->whereIn('users.id', $this->deliveries()->select('user_id')->getQuery());
        }

        if ($this->audience_mode === self::ADMINS) {
            $senderId ??= $this->reviewed_by;

            return $query->where('role', User::ROLE_ADMIN)->when($senderId !== null, fn (Builder $users) => $users->whereKeyNot($senderId));
        }

        $query->where('role', User::ROLE_STUDENT);
        if ($this->audience_mode === self::ALL_STUDENTS) {
            return $query;
        }

        if ($this->languages !== []) {
            $query->whereIn('preferred_language', $this->languages);
        }

        if (! empty($this->program_ids)) {
            $query->where(function (Builder $students): void {
                $students->whereIn('program_id', $this->program_ids);
                if ($this->without_program) {
                    $students->orWhereNull('program_id');
                }
            });
        } elseif ($this->without_program) {
            $query->whereNull('program_id');
        }

        if ($this->without_submissions) {
            $query->whereDoesntHave('submittedResources', fn (Builder $resources) => $resources->has('files'));
        } elseif ($this->minimum_submissions > 0) {
            $query->whereHas('submittedResources', fn (Builder $resources) => $resources->has('files'), '>=', $this->minimum_submissions);
        }

        if ($this->joined_before !== null) {
            $query->where('created_at', '<', $this->joined_before);
        }

        return $query;
    }
}
