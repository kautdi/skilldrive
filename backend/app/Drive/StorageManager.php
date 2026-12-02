<?php

namespace App\Drive;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

final class StorageManager
{
    public function mode(): string
    {
        return (string) config('drive.driver');
    }

    public function providerNames(string $mode): array
    {
        return match ($mode) {
            'telegram' => ['telegram'],
            'mirror', 'test' => ['telegram', 'discord'],
            default => [],
        };
    }

    public function providers(?string $mode = null): array
    {
        $mode ??= $this->mode();
        if ($mode === 'test' && app()->environment('local', 'testing')) {
            return [
                'telegram' => new TestStorage(config('drive.test_path').'/a'),
                'discord' => new TestStorage(config('drive.test_path').'/b'),
            ];
        }

        if (!in_array($mode, ['telegram', 'mirror'], true) || !$this->kek() || !config('drive.telegram_token') || !config('drive.telegram_chat')) {
            return [];
        }

        $telegram = ['telegram' => new TelegramStorageAdapter];
        if ($mode === 'telegram') {
            return $telegram;
        }

        return config('drive.discord_token') && config('drive.discord_channel')
            ? [...$telegram, 'discord' => new DiscordStorageAdapter]
            : [];
    }

    public function chunkSize(string $mode): int
    {
        $providers = $this->providers($mode);
        abort_if(!$providers, 503, 'Хранилище не настроено.');
        $size = min(8 * 1024 * 1024, ...array_map(fn ($provider) => $provider->capabilities()['limit'] - 28, array_values($providers)));
        abort_if($size < 65536, 503, 'Лимит провайдера слишком мал.');
        return $size;
    }

    public function chunkStatus(string $mode, object $chunk): string
    {
        $providers = $this->providerNames($mode);
        $available = count(array_filter($providers, fn ($name) => !empty($chunk->$name)));
        return match (true) {
            $available === 0 => 'uploading',
            $available < count($providers) => 'degraded',
            default => 'completed',
        };
    }

    private function kek(): ?string
    {
        $value = base64_decode((string) config('drive.kek'), true);
        return is_string($value) && strlen($value) === 32 ? $value : null;
    }

    private function encrypt(string $payload, string $key, string $aad): string
    {
        $nonce = random_bytes(12);
        $ciphertext = openssl_encrypt($payload, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed');
        }
        return $nonce.$tag.$ciphertext;
    }

    private function decrypt(string $payload, string $key, string $aad): string
    {
        $plaintext = strlen($payload) >= 28 ? openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16), $aad) : false;
        if ($plaintext === false) {
            throw new RuntimeException('Authentication failed');
        }
        return $plaintext;
    }

    public function createKey(string $id, string $mode): string
    {
        $dek = random_bytes(32);
        if ($mode === 'test') {
            return 'test:'.Crypt::encryptString(base64_encode($dek));
        }
        $kek = $this->kek() ?? throw new RuntimeException('Missing storage key');
        return 'k1:'.base64_encode($this->encrypt($dek, $kek, $id));
    }

    private function key(object $version): string
    {
        [$format, $payload] = explode(':', $version->wrapped_key, 2);
        return match ($format) {
            'k1' => $this->decrypt(base64_decode($payload), $this->kek() ?? throw new RuntimeException('Missing storage key'), $version->id),
            'test' => base64_decode(Crypt::decryptString($payload)),
            default => throw new RuntimeException('Unknown key format'),
        };
    }

    public function seal(object $version, int $index, string $part): string
    {
        return $this->encrypt($part, $this->key($version), $version->id.':'.$index);
    }

    public function read(object $version, object $chunk): array
    {
        $key = $this->key($version);
        foreach ($this->providers($version->storage_mode) as $name => $provider) {
            if (!$chunk->$name) {
                continue;
            }
            try {
                $reference = Crypt::decrypt($chunk->$name);
                $sealed = $provider->get($reference);
                $part = $this->decrypt($sealed, $key, $version->id.':'.$chunk->idx);
                if (strlen($part) === (int) $chunk->size && hash_equals($chunk->sha256, hash('sha256', $part))) {
                    return [$part, $sealed];
                }
            } catch (Throwable) {
                continue;
            }
        }
        abort(503, 'Часть файла временно недоступна или повреждена.');
    }

    public function health(): array
    {
        $result = ['telegram' => 'disabled', 'discord' => 'disabled'];
        foreach ($this->providers() as $name => $provider) {
            try {
                $result[$name] = $provider->health() ? 'online' : 'offline';
            } catch (Throwable) {
                $result[$name] = 'offline';
            }
        }
        return $result;
    }
}
