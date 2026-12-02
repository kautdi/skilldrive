<?php

namespace App\Drive;

use RuntimeException;

final class TelegramStorageAdapter extends RemoteStorage
{
    private function url(string $method): string { return 'https://api.telegram.org/bot'.config('drive.telegram_token').'/'.$method; }

    protected function provider(): string { return 'telegram'; }

    public function capabilities(): array { return ['limit' => 20000000]; }

    public function put(string $name, string $payload): array
    {
        $chat = config('drive.telegram_chat');
        $data = $this->verify($this->http()->attach('document', $payload, $name)
            ->post($this->url('sendDocument'), ['chat_id' => $chat, 'disable_content_type_detection' => 'true']))->json('result');
        return ['file' => $data['document']['file_id'], 'message' => $data['message_id'], 'chat' => $data['chat']['id']];
    }

    private function file(array $reference): string
    {
        $path = $this->verify($this->http()->post($this->url('getFile'), ['file_id' => $reference['file']]))->json('result.file_path');
        if (!is_string($path) || !preg_match('#^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#D', $path) || preg_match('#(?:^|/)\.\.?(/|$)#', $path)) {
            throw new RuntimeException('Invalid Telegram file location');
        }
        return 'https://api.telegram.org/file/bot'.config('drive.telegram_token').'/'.$path;
    }

    public function get(array $reference): string { return $this->verify($this->http()->get($this->file($reference)))->body(); }

    public function delete(array $reference): void
    {
        $response = $this->http()->post($this->url('deleteMessage'), ['chat_id' => $reference['chat'], 'message_id' => $reference['message']]);
        if ($response->status() === 400 && str_contains((string) $response->json('description'), 'message to delete not found')) {
            return;
        }
        $this->verify($response);
    }

    public function stat(array $reference): bool { return $this->file($reference) !== ''; }

    public function health(): bool
    {
        return (bool) $this->verify($this->http()->post($this->url('getChat'), ['chat_id' => config('drive.telegram_chat')]))->json('ok');
    }
}
