<?php

namespace App\Drive;

interface StorageProviderInterface
{
    public function capabilities(): array;
    public function put(string $name, string $payload): array;
    public function get(array $reference): string;
    public function delete(array $reference): void;
    public function stat(array $reference): bool;
    public function health(): bool;
}
