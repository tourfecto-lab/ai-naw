<?php
/**
 * Adapter interface for shared/object storage (S3-compatible, shared volume client, ...).
 * No concrete cloud client ships by default: the local driver stays the default and nothing changes
 * until an adapter is registered with CreativeStorage::useObjectStore().
 * Keys are always bare file names such as "media_12_ab34.jpg" (never paths).
 */
interface CreativeObjectStore
{
    public function put(string $key, string $data): bool;
    public function get(string $key): ?string;
    public function exists(string $key): bool;
    public function delete(string $key): bool;
}
