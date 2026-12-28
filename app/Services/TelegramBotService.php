<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramBotService
{
    public const MAX_MESSAGE_LENGTH = 3900; // Safe margin below Telegram's hard 4096-character limit

    protected function botToken(): string
    {
        return trim((string) config('services.telegram.bot_token', ''));
    }

    protected function apiBase(): string
    {
        return rtrim((string) config('services.telegram.api_base', 'https://api.telegram.org'), '/');
    }

    public function isConfigured(): bool
    {
        return $this->botToken() !== '';
    }

    protected function endpoint(string $method): string
    {
        return $this->apiBase() . '/bot' . $this->botToken() . '/' . ltrim($method, '/');
    }

    /**
     * Send an HTML-formatted message with automatic safe chunking under 4096 characters.
     *
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array{ok: bool, message_id: int|null, chunks_sent: int, error: string|null, raw: array<string, mixed>}
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?int $threadId = null,
        ?array $replyMarkup = null
    ): array {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'message_id' => null,
                'chunks_sent' => 0,
                'error' => 'TELEGRAM_BOT_TOKEN is not configured.',
                'raw' => [],
            ];
        }

        $chunks = $this->chunkMessage($text, self::MAX_MESSAGE_LENGTH);
        $totalChunks = count($chunks);
        $lastMessageId = null;
        $lastRaw = [];
        $chunksSent = 0;

        foreach ($chunks as $idx => $chunk) {
            $payload = [
                'chat_id' => $chatId,
                'text' => $chunk,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];

            if ($threadId !== null && $threadId > 0) {
                $payload['message_thread_id'] = $threadId;
            }

            // Attach inline keyboard only on the final chunk so controls sit cleanly at the bottom
            if ($replyMarkup !== null && $idx === ($totalChunks - 1)) {
                $payload['reply_markup'] = $replyMarkup;
            }

            $result = $this->request('sendMessage', $payload);
            $lastRaw = $result['raw'];

            if (! $result['ok']) {
                return [
                    'ok' => false,
                    'message_id' => $lastMessageId,
                    'chunks_sent' => $chunksSent,
                    'error' => $result['error'],
                    'raw' => $lastRaw,
                ];
            }

            $chunksSent++;
            $msgId = data_get($lastRaw, 'result.message_id');
            if (is_numeric($msgId)) {
                $lastMessageId = (int) $msgId;
            }
        }

        return [
            'ok' => true,
            'message_id' => $lastMessageId,
            'chunks_sent' => $chunksSent,
            'error' => null,
            'raw' => $lastRaw,
        ];
    }

    /**
     * Acknowledge an inline button click immediately so Telegram clears the loading spinner.
     *
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => []];
        }

        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];
        if ($text !== null && trim($text) !== '') {
            $payload['text'] = mb_substr(trim($text), 0, 195);
        }

        return $this->request('answerCallbackQuery', $payload);
    }

    /**
     * Edit an existing Telegram message's HTML text and optional inline keyboard.
     *
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null
    ): array {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => []];
        }

        $safeText = mb_strlen($text) > self::MAX_MESSAGE_LENGTH
            ? mb_substr($text, 0, self::MAX_MESSAGE_LENGTH - 3) . '...'
            : $text;

        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $safeText,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->request('editMessageText', $payload);
    }

    /**
     * Register the HTTPS webhook URL with Telegram.
     *
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    public function setWebhook(string $url, ?string $secretToken = null): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => []];
        }

        $payload = [
            'url' => trim($url),
            'allowed_updates' => ['message', 'callback_query'],
            'drop_pending_updates' => false,
        ];

        $effectiveSecret = $secretToken !== null
            ? trim($secretToken)
            : trim((string) config('services.telegram.webhook_secret', ''));

        if ($effectiveSecret !== '') {
            $payload['secret_token'] = $effectiveSecret;
        }

        return $this->request('setWebhook', $payload);
    }

    /**
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    public function deleteWebhook(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => []];
        }

        return $this->request('deleteWebhook', ['drop_pending_updates' => false]);
    }

    /**
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    public function getWebhookInfo(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => []];
        }

        return $this->request('getWebhookInfo', [], 'get');
    }

    /**
     * Fetch bot profile metadata (`username`, `id`, `first_name`).
     *
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>, bot: array<string, mixed>|null}
     */
    public function getMe(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN is not configured.', 'raw' => [], 'bot' => null];
        }

        $res = $this->request('getMe', [], 'get');

        return [
            'ok' => $res['ok'],
            'error' => $res['error'],
            'raw' => $res['raw'],
            'bot' => $res['ok'] && is_array($res['raw']['result'] ?? null) ? $res['raw']['result'] : null,
        ];
    }

    /**
     * Split long text cleanly into chunks under `$maxLength` without cutting mid-word or mid-HTML tag.
     *
     * @return list<string>
     */
    public function chunkMessage(string $text, int $maxLength = self::MAX_MESSAGE_LENGTH): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return ['(Empty message)'];
        }

        $maxLength = max(256, min(4090, $maxLength));
        if (mb_strlen($clean) <= $maxLength) {
            return [$clean];
        }

        $chunks = [];
        $remaining = $clean;

        while (mb_strlen($remaining) > $maxLength) {
            $slice = mb_substr($remaining, 0, $maxLength);
            $splitAt = null;

            // Prefer paragraph break, then newline, then whitespace
            $paraBreak = mb_strrpos($slice, "\n\n");
            if ($paraBreak !== false && $paraBreak > (int) ($maxLength * 0.45)) {
                $splitAt = $paraBreak;
            } else {
                $lineBreak = mb_strrpos($slice, "\n");
                if ($lineBreak !== false && $lineBreak > (int) ($maxLength * 0.45)) {
                    $splitAt = $lineBreak;
                } else {
                    $spaceBreak = mb_strrpos($slice, ' ');
                    if ($spaceBreak !== false && $spaceBreak > (int) ($maxLength * 0.45)) {
                        $splitAt = $spaceBreak;
                    }
                }
            }

            if ($splitAt === null) {
                $splitAt = $maxLength;
            }

            // Avoid splitting inside an unclosed HTML tag like `<a href="...">`
            $candidate = mb_substr($remaining, 0, $splitAt);
            $lastOpen = mb_strrpos($candidate, '<');
            $lastClose = mb_strrpos($candidate, '>');
            if ($lastOpen !== false && ($lastClose === false || $lastOpen > $lastClose) && $lastOpen > 0) {
                $splitAt = $lastOpen;
                $candidate = mb_substr($remaining, 0, $splitAt);
            }

            $piece = trim($candidate);
            if ($piece !== '') {
                $chunks[] = $piece;
            }

            $remaining = ltrim(mb_substr($remaining, $splitAt));
        }

        if ($remaining !== '') {
            $chunks[] = $remaining;
        }

        return ! empty($chunks) ? $chunks : [$clean];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, error: string|null, raw: array<string, mixed>}
     */
    protected function request(string $method, array $payload = [], string $httpVerb = 'post'): array
    {
        try {
            $verifySsl = (bool) config('services.telegram.verify_ssl', true);
            $client = Http::connectTimeout(5)
                ->timeout(15)
                ->acceptJson()
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying());

            $response = $httpVerb === 'get'
                ? $client->get($this->endpoint($method), $payload)
                : $client->post($this->endpoint($method), $payload);

            $json = $response->json();
            if (! is_array($json)) {
                $json = ['raw_body' => $response->body()];
            }

            if ($response->successful() && ! empty($json['ok'])) {
                return [
                    'ok' => true,
                    'error' => null,
                    'raw' => $json,
                ];
            }

            $errMsg = (string) ($json['description'] ?? ('Telegram API HTTP ' . $response->status()));
            Log::warning("TelegramBotService::{$method} failed", [
                'status' => $response->status(),
                'error' => $errMsg,
            ]);

            return [
                'ok' => false,
                'error' => $errMsg,
                'raw' => $json,
            ];
        } catch (Throwable $e) {
            Log::warning("TelegramBotService::{$method} exception", [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'raw' => [],
            ];
        }
    }
}
