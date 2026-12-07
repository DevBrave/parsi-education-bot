<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected string $botToken;

    protected string $baseUrl;

    public function __construct()
    {
        $this->botToken = (string) config('telegram.bot_token');
        $this->baseUrl = config('telegram.api_url').$this->botToken;
    }

    /**
     * Get an HTTP client instance configured with timeout and optional proxy.
     */
    protected function client(int $timeout = 15, int $connectTimeout = 8): PendingRequest
    {
        $client = Http::timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withHeaders([
                'Connection' => 'keep-alive',
            ]);

        $proxy = config('telegram.proxy') ?: env('TELEGRAM_PROXY') ?: env('HTTPS_PROXY') ?: env('HTTP_PROXY');
        if (! empty($proxy)) {
            $client = $client->withOptions(['proxy' => $proxy]);
        }

        return $client;
    }

    /**
     * Send a text message to a Telegram chat.
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): Response {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->client()->post("{$this->baseUrl}/sendMessage", $payload);

        if ($response->failed()) {
            bot_log('telegram')->error('Telegram sendMessage failed', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
        }

        return $response;
    }

    public function sendAnnouncement(User $recipient, Announcement $announcement): Response
    {
        $keyboard = null;
        if ($announcement->include_menu_button) {
            $action = $announcement->button_url
                ? ['url' => $announcement->button_url]
                : ['callback_data' => 'open_main_menu'];
            $text = $announcement->button_text ?? __('bot.menu.open_menu', [], $recipient->preferred_language ?? 'en');
            $keyboard = ['inline_keyboard' => [[['text' => $text] + $action]]];
        }

        return $this->sendMessage($recipient->telegram_user_id, e($announcement->message), $keyboard);
    }

    /**
     * Register the webhook with Telegram API.
     */
    public function setWebhook(string $url, ?string $secretToken = null): Response
    {
        $payload = [
            'url' => $url,
            'allowed_updates' => ['message', 'callback_query', 'inline_query', 'chosen_inline_result'],
        ];

        if ($secretToken !== null) {
            $payload['secret_token'] = $secretToken;
        }

        return $this->client()->post("{$this->baseUrl}/setWebhook", $payload);
    }

    /**
     * Get webhook info status from Telegram.
     */
    public function getWebhookInfo(): Response
    {
        return $this->client()->get("{$this->baseUrl}/getWebhookInfo");
    }

    /**
     * Edit an existing message's text and optional inline keyboard.
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): Response {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->client()->post("{$this->baseUrl}/editMessageText", $payload);

        if ($response->failed()) {
            bot_log('telegram')->error('Telegram editMessageText failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
        }

        return $response;
    }

    /**
     * Edit an existing message caption (for documents, photos, media).
     */
    public function editMessageCaption(
        int|string $chatId,
        int $messageId,
        string $caption,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): Response {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'caption' => $caption,
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->client()->post("{$this->baseUrl}/editMessageCaption", $payload);

        if ($response->failed()) {
            bot_log('telegram')->error('Telegram editMessageCaption failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
        }

        return $response;
    }

    /**
     * Acknowledge an inline button press (removes the loading spinner).
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): ?Response
    {
        $payload = [
            'callback_query_id' => $callbackQueryId,
        ];

        if ($text !== null) {
            $payload['text'] = $text;
        }

        try {
            return $this->client(5, 3)->post("{$this->baseUrl}/answerCallbackQuery", $payload);
        } catch (\Throwable $e) {
            bot_log('telegram')->warning('Telegram answerCallbackQuery failed or timed out: '.$e->getMessage(), [
                'callback_query_id' => $callbackQueryId,
            ]);

            return null;
        }
    }

    /**
     * Answer an inline query (for typing @botusername query in any chat).
     */
    public function answerInlineQuery(string $inlineQueryId, array $results, int $cacheTime = 60, bool $isPersonal = false): ?Response
    {
        $payload = [
            'inline_query_id' => $inlineQueryId,
            'results' => json_encode($results),
            'cache_time' => $cacheTime,
        ];

        if ($isPersonal) {
            $payload['is_personal'] = true;
        }

        try {
            $response = $this->client(5, 3)->post("{$this->baseUrl}/answerInlineQuery", $payload);
            if (! $response->json('ok')) {
                bot_log('telegram')->error('Telegram answerInlineQuery rejected by Telegram API', [
                    'inline_query_id' => $inlineQueryId,
                    'status' => $response->status(),
                    'response' => $response->json(),
                ]);
            }

            return $response;
        } catch (\Throwable $e) {
            bot_log('telegram')->warning('Telegram answerInlineQuery failed: '.$e->getMessage(), [
                'inline_query_id' => $inlineQueryId,
            ]);

            return null;
        }
    }

    /**
     * Upload and send a document from a local file path to Telegram.
     * Returns file_id and file_unique_id on success.
     */
    public function uploadDocument(
        string|int $chatId,
        string $filePath,
        string $filename,
        ?string $caption = null,
        string $parseMode = 'HTML'
    ): ?array {
        $payload = [
            'chat_id' => $chatId,
        ];

        if ($caption !== null) {
            $payload['caption'] = $caption;
            $payload['parse_mode'] = $parseMode;
        }

        if (! file_exists($filePath)) {
            bot_log('telegram')->error("uploadDocument file not found: {$filePath}");

            return null;
        }

        $stream = fopen($filePath, 'r');
        if (! $stream) {
            bot_log('telegram')->error("uploadDocument failed to open file stream: {$filePath}");

            return null;
        }

        $started = microtime(true);
        $size = filesize($filePath);
        $timeout = max(1, (int) config(
            $size <= 5 * 1024 * 1024 ? 'telegram.small_upload_timeout' : 'telegram.upload_timeout',
            $size <= 5 * 1024 * 1024 ? 60 : 300,
        ));
        bot_log('telegram')->info('Telegram document upload started', [
            'filename' => $filename, 'size_bytes' => $size, 'timeout_seconds' => $timeout,
        ]);

        try {
            $response = $this->client($timeout, max(1, (int) config('telegram.upload_connect_timeout', 10)))
                ->attach('document', $stream, $filename)
                ->post("{$this->baseUrl}/sendDocument", $payload);

            if (! $response->json('ok')) {
                bot_log('telegram')->error('Telegram uploadDocument failed', [
                    'chat_id' => $chatId,
                    'response' => $response->json(),
                ]);

                return null;
            }

            $document = $response->json('result.document');

            return [
                'file_id' => $document['file_id'] ?? null,
                'file_unique_id' => $document['file_unique_id'] ?? null,
                'message_id' => $response->json('result.message_id'),
            ];
        } catch (\Throwable $e) {
            bot_log('telegram')->error('Telegram uploadDocument exception: '.$e->getMessage(), [
                'chat_id' => $chatId,
                'filename' => $filename,
            ]);

            return null;
        } finally {
            bot_log('telegram')->info('Telegram document upload finished', [
                'filename' => $filename,
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ]);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Send an existing Telegram document by file_id with optional caption.
     */
    public function sendDocument(
        int|string $chatId,
        string $fileId,
        ?string $caption = null,
        string $parseMode = 'HTML',
        ?array $replyMarkup = null
    ): Response {
        $payload = [
            'chat_id' => $chatId,
            'document' => $fileId,
        ];

        if ($caption !== null) {
            $payload['caption'] = $caption;
            $payload['parse_mode'] = $parseMode;
        }

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->client()->post("{$this->baseUrl}/sendDocument", $payload);
        if (! $response->json('ok')) {
            bot_log('telegram')->error('Telegram sendDocument failed', [
                'chat_id' => $chatId,
                'description' => $response->json('description'),
            ]);
        }

        return $response;
    }

    /**
     * Send an existing Telegram photo by file_id with optional caption.
     */
    public function sendPhoto(
        int|string $chatId,
        string $fileId,
        ?string $caption = null,
        string $parseMode = 'HTML',
        ?array $replyMarkup = null
    ): Response {
        $payload = [
            'chat_id' => $chatId,
            'photo' => $fileId,
        ];

        if ($caption !== null) {
            $payload['caption'] = $caption;
            $payload['parse_mode'] = $parseMode;
        }

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->client()->post("{$this->baseUrl}/sendPhoto", $payload);
        if (! $response->json('ok')) {
            bot_log('telegram')->error('Telegram sendPhoto failed', [
                'chat_id' => $chatId,
                'description' => $response->json('description'),
            ]);
        }

        return $response;
    }

    /**
     * Send a group of photos or documents as an album (sendMediaGroup).
     *
     * @param  array  $media  Array of InputMedia items (2 to 10 items)
     */
    public function sendMediaGroup(int|string $chatId, array $media): Response
    {
        $payload = [
            'chat_id' => $chatId,
            'media' => $media,
        ];

        $response = $this->client(120, 15)->post("{$this->baseUrl}/sendMediaGroup", $payload);

        if (! $response->json('ok')) {
            bot_log('telegram')->error('Telegram sendMediaGroup failed', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'description' => $response->json('description'),
            ]);
        }

        return $response;
    }

    public function getMe(): Response
    {
        return $this->client()->get("{$this->baseUrl}/getMe");
    }

    /**
     * Retrieve file metadata (including file_path) from Telegram.
     */
    public function getFile(string $fileId): ?array
    {
        $response = $this->client()->post("{$this->baseUrl}/getFile", [
            'file_id' => $fileId,
        ]);

        if ($response->json('ok')) {
            return $response->json('result');
        }

        bot_log('telegram')->error('Telegram getFile failed', [
            'file_id' => $fileId,
            'response' => $response->json(),
        ]);

        return null;
    }

    /**
     * Generate the direct download URL for a file using its Telegram file_path.
     */
    public function getFileDownloadUrl(string $filePath): string
    {
        return "https://api.telegram.org/file/bot{$this->botToken}/{$filePath}";
    }

    /**
     * Delete a message from a chat or channel by its message ID.
     */
    public function deleteMessage(int|string $chatId, int|string $messageId): Response
    {
        $response = $this->client()->post("{$this->baseUrl}/deleteMessage", [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ]);

        if (! $response->json('ok')) {
            $this->log('warning', 'Telegram deleteMessage failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'response' => $response->json(),
            ]);
        }

        return $response;
    }

    /**
     * Log to the dedicated telegram channel.
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        bot_log('telegram')->$level($message, $context);
    }
}
