<?php

namespace App\Drive;

use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

final class DiscordStorageAdapter extends RemoteStorage
{
    protected function provider(): string { return 'discord'; }

    private function bot(): PendingRequest
    {
        return $this->http()->withToken(config('drive.discord_token'), 'Bot')
            ->withUserAgent('DiscordBot (https://github.com/clouddrive, 0.1.0)');
    }

    private function channel(string $id): string { return 'https://discord.com/api/v10/channels/'.$id; }

    public function capabilities(): array { return ['limit' => (int) config('drive.discord_part_limit')]; }

    public function put(string $name, string $payload): array
    {
        $channel = config('drive.discord_channel');
        $data = $this->verify($this->bot()->attach('files[0]', $payload, $name)
            ->post($this->channel($channel).'/messages', ['payload_json' => '{"allowed_mentions":{"parse":[]}}']))->json();
        return ['channel' => $channel, 'message' => $data['id'], 'attachment' => $data['attachments'][0]['id']];
    }

    private function attachment(array $reference): string
    {
        $response = $this->verify($this->bot()->get($this->channel($reference['channel']).'/messages/'.$reference['message']));
        foreach ($response->json('attachments', []) as $attachment) {
            if ($attachment['id'] !== $reference['attachment']) {
                continue;
            }
            $url = $attachment['url'];
            $parts = parse_url($url);
            if (($parts['scheme'] ?? '') === 'https' && in_array($parts['host'] ?? '', ['cdn.discordapp.com','media.discordapp.net'], true)
                && !isset($parts['user'], $parts['pass']) && (!isset($parts['port']) || $parts['port'] === 443)) {
                return $url;
            }
        }
        throw new RuntimeException('Discord attachment missing');
    }

    public function get(array $reference): string { return $this->verify($this->http()->get($this->attachment($reference)))->body(); }

    public function delete(array $reference): void
    {
        $this->verify($this->bot()->delete($this->channel($reference['channel']).'/messages/'.$reference['message']), true);
    }

    public function stat(array $reference): bool { return $this->attachment($reference) !== ''; }

    public function health(): bool { return (bool) $this->verify($this->bot()->get($this->channel(config('drive.discord_channel'))))->json('id'); }
}
