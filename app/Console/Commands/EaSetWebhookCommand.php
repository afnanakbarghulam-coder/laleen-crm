<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use Illuminate\Console\Command;

class EaSetWebhookCommand extends Command
{
    protected $signature = 'ea:set-webhook
        {url? : Full HTTPS webhook URL (defaults to APP_URL/api/telegram/webhook)}
        {--info : Show current Telegram webhook info without modifying it}
        {--delete : Delete the currently registered Telegram webhook}';

    protected $description = 'Register, inspect, or remove the @Laleen_bot Telegram webhook URL.';

    public function handle(TelegramBotService $telegram): int
    {
        if (! $telegram->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN is not configured in .env / services.telegram.bot_token.');

            return self::FAILURE;
        }

        if ($this->option('info')) {
            $info = $telegram->getWebhookInfo();
            if (! $info['ok']) {
                $this->error('Failed to read webhook info: ' . $info['error']);

                return self::FAILURE;
            }
            $result = $info['raw']['result'] ?? [];
            $this->info('Telegram Webhook Info:');
            $this->line('  URL: ' . ($result['url'] ?: '(none)'));
            $this->line('  Pending updates: ' . (int) ($result['pending_update_count'] ?? 0));
            if (! empty($result['last_error_message'])) {
                $this->warn('  Last error: ' . $result['last_error_message']);
            }

            return self::SUCCESS;
        }

        if ($this->option('delete')) {
            $del = $telegram->deleteWebhook();
            if (! $del['ok']) {
                $this->error('Failed to delete webhook: ' . $del['error']);

                return self::FAILURE;
            }
            $this->info('Telegram webhook deleted cleanly.');

            return self::SUCCESS;
        }

        $url = trim((string) ($this->argument('url') ?? ''));
        if ($url === '') {
            $appUrl = rtrim((string) config('app.url', ''), '/');
            $url = $appUrl . '/api/telegram/webhook';
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            $this->warn("Note: Telegram requires a public HTTPS webhook URL in production. Attempting registration for: {$url}");
        }

        $res = $telegram->setWebhook($url);
        if (! $res['ok']) {
            $this->error('Failed to set webhook: ' . $res['error']);

            return self::FAILURE;
        }

        $this->info("Telegram webhook registered successfully: {$url}");

        return self::SUCCESS;
    }
}
