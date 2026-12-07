<?php

namespace App\Jobs;

use App\Models\AnnouncementDelivery;
use App\Services\TelegramService;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;

class SendAnnouncementDelivery implements ShouldQueue
{
    use Queueable;

    public const MESSAGES_PER_SECOND = 8;

    public int $maxExceptions = 4;

    public int $timeout = 25;

    public bool $failOnTimeout = true;

    private string $claimToken;

    public function __construct(public int $deliveryId)
    {
        $this->claimToken = (string) Str::uuid();
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(TelegramService $telegram): void
    {
        $claimed = AnnouncementDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', AnnouncementDelivery::PENDING)
            ->whereHas('announcement', fn ($query) => $query->whereNotNull('queued_at'))
            ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->update(['status' => AnnouncementDelivery::SENDING, 'claim_token' => $this->claimToken]);
        if ($claimed !== 1) {
            if ($this->attempts() > 1) {
                $this->failed();
            }

            return;
        }

        $delivery = AnnouncementDelivery::query()->with('announcement')->find($this->deliveryId);
        $announcement = $delivery?->announcement;
        $recipient = $delivery?->user_id ? $announcement?->matchingRecipients()->find($delivery->user_id) : null;
        if ($announcement === null || $recipient === null) {
            $this->complete(AnnouncementDelivery::SKIPPED);

            return;
        }

        if (! $this->reserveSendSlot($recipient->telegram_user_id)) {
            $this->postpone(1);

            return;
        }

        try {
            $response = $telegram->sendAnnouncement($recipient, $announcement);
        } catch (ConnectionException) {
            $this->complete(AnnouncementDelivery::UNCONFIRMED);

            return;
        }

        $ok = $response->json('ok');
        if ($response->successful() && $ok === true) {
            $this->complete(AnnouncementDelivery::SENT, [
                'sent_at' => now(),
                'telegram_message_id' => $response->json('result.message_id'),
            ]);

            return;
        }

        $error = $response->json('error_code');
        $code = is_int($error) && $error >= 400 && $error <= 599 ? $error : $response->status();
        if ($code === 429) {
            $this->postpone(max(1, (int) $response->json('parameters.retry_after', 5)));

            return;
        }

        $status = $code >= 400 && $code < 500 && $ok === false
            ? AnnouncementDelivery::FAILED
            : AnnouncementDelivery::UNCONFIRMED;
        $this->complete($status, ['telegram_error_code' => $code]);
    }

    public function failed(): void
    {
        $this->complete(AnnouncementDelivery::UNCONFIRMED);
    }

    private function reserveSendSlot(int $chatId): bool
    {
        // Every queue worker needs to see the same recent sends, even with a local default cache store.
        $cache = Cache::store('database');
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('The database cache store must support atomic locks.');
        }
        $key = 'telegram:announcements:recent-sends';

        return $store->lock($key.':lock', 5)->get(function () use ($cache, $key, $chatId): bool {
            $now = now()->getTimestampMs();
            $recent = array_filter($cache->get($key, []), fn (int $sentAt): bool => $sentAt > $now - 1000);

            if (count($recent) >= self::MESSAGES_PER_SECOND || isset($recent[$chatId])) {
                return false;
            }

            $recent[$chatId] = $now;

            return $cache->put($key, $recent, 2);
        });
    }

    private function postpone(int $seconds): void
    {
        $this->complete(AnnouncementDelivery::PENDING, ['retry_at' => now()->addSeconds($seconds)]);
        $this->release($seconds);
    }

    /** @param array<string, mixed> $details */
    private function complete(string $status, array $details = []): void
    {
        AnnouncementDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', AnnouncementDelivery::SENDING)
            ->where('claim_token', $this->claimToken)
            ->update($details + ['status' => $status, 'claim_token' => null, 'retry_at' => null]);
    }
}
