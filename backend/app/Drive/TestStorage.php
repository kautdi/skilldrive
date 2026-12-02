<?php

namespace App\Drive;

use RuntimeException;

final class TestStorage implements StorageProviderInterface
{
    public function __construct(private string $directory) {}

    public function capabilities(): array { return ['limit' => 8388636]; }

    public function put(string $name, string $payload): array
    {
        if (is_file($this->directory.'/.offline')) {
            throw new RuntimeException('Test replica offline');
        }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Test storage unavailable');
        }
        $path = $this->path(['name' => $name]);
        $temporary = $path.'.'.bin2hex(random_bytes(8));
        try {
            if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload) || !rename($temporary, $path)) {
                throw new RuntimeException('Test storage write failed');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return ['name' => $name];
    }

    public function get(array $reference): string
    {
        if (!$this->stat($reference) || ($data = file_get_contents($this->path($reference))) === false) {
            throw new RuntimeException('Test replica missing');
        }
        return $data;
    }

    public function delete(array $reference): void
    {
        $path = $this->path($reference);
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Test storage delete failed');
        }
    }

    public function stat(array $reference): bool { return $this->health() && is_file($this->path($reference)); }

    public function health(): bool { return !is_file($this->directory.'/.offline'); }

    private function path(array $reference): string
    {
        if (!preg_match('/^[a-f0-9-]+_[0-9]+[.]bin$/D', $reference['name'])) {
            throw new RuntimeException('Invalid test object identifier');
        }
        return $this->directory.'/'.$reference['name'];
    }
}
