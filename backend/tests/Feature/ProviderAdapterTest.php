<?php

namespace Tests\Feature;

use App\Drive\DiscordStorageAdapter;
use App\Drive\TelegramStorageAdapter;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class ProviderAdapterTest extends TestCase
{
    public function test_discord_resolves_a_fresh_cdn_url_from_a_message(): void
    {
        config(['drive.discord_channel' => '42', 'drive.discord_token' => 'fake-for-test']);
        Http::preventStrayRequests();
        $original = 'https://discord.com/api/v10/channels/42/messages';
        $cdn = 'https://cdn.discordapp.com/attachments/42/116/part.bin?ex=short-lived';
        Http::fake([
            $original => Http::response(['id' => '115', 'attachments' => [['id' => '116', 'url' => 'https://cdn.discordapp.com/old']]], 200),
            $original.'/115' => Http::response(['id' => '115', 'attachments' => [['id' => '116', 'url' => $cdn]]], 200),
            $cdn => Http::response('sealed'),
        ]);
        $provider = new DiscordStorageAdapter;
        $reference = $provider->put('part.bin', 'sealed');
        $this->assertSame(['channel' => '42', 'message' => '115', 'attachment' => '116'], $reference);
        $this->assertSame('sealed', $provider->get($reference));
        Http::assertSent(fn ($request) => $request->url() === $original && $request->hasHeader('Authorization', 'Bot fake-for-test'));
        Http::assertSent(fn ($request) => $request->url() === $cdn && !$request->hasHeader('Authorization'));
    }

    public function test_telegram_respects_provider_retry_after(): void
    {
        config(['drive.telegram_chat' => '-100123', 'drive.telegram_token' => 'fake-for-test']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['retry_after' => 8]], 429)]);
        $provider = new TelegramStorageAdapter;
        foreach ([1, 2] as $attempt) {
            try {
                $provider->put('part.bin', 'sealed');
                $this->fail('Request unexpectedly succeeded');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($attempt === 1 ? '429' : 'rate limited', $exception->getMessage());
            }
        }
        Http::assertSentCount(1);
    }
}
