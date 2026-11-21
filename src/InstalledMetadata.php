<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

/**
 * Validates the actual generated Composer runtime API document before handing it back to Composer.
 * @phpstan-type VersionRecord array{dev_requirement:bool, reference:?string, pretty_version?:string, version?:string, type?:string, install_path?:string, aliases?:list<string>, replaced?:list<string>, provided?:list<string>}
 * @phpstan-type Snapshot array{root:array{name:string, pretty_version:string, version:string, reference:?string, type:string, install_path:string, aliases:list<string>, dev:bool}, versions:array<string, VersionRecord>}
 */
final class InstalledMetadata
{
    /**
     * @return Snapshot
     */
    public static function read(string $path): array
    {
        $data = MetadataReader::read($path);
        $root = $data['root'] ?? null;
        $versions = $data['versions'] ?? null;
        if (!is_array($root) || !is_array($versions)) throw new \RuntimeException('Invalid installed version metadata.');
        $validated = [];
        foreach ($versions as $name => $record) {
            if (!is_string($name) || !is_array($record)) throw new \RuntimeException('Invalid installed package version.');
            $pretty = self::readOptionalString($record, 'pretty_version');
            $version = self::readOptionalString($record, 'version');
            $type = self::readOptionalString($record, 'type');
            $installPath = self::readOptionalString($record, 'install_path');
            $validated[$name] = [
                'dev_requirement' => self::readBoolean($record, 'dev_requirement'),
                'reference' => self::readOptionalString($record, 'reference'),
                ...($pretty === null ? [] : ['pretty_version' => $pretty]),
                ...($version === null ? [] : ['version' => $version]),
                ...($type === null ? [] : ['type' => $type]),
                ...($installPath === null ? [] : ['install_path' => $installPath]),
                ...(array_key_exists('aliases', $record) ? ['aliases' => self::readStrings($record['aliases'])] : []),
                ...(array_key_exists('replaced', $record) ? ['replaced' => self::readStrings($record['replaced'])] : []),
                ...(array_key_exists('provided', $record) ? ['provided' => self::readStrings($record['provided'])] : []),
            ];
        }
        return ['root' => [
            'name' => self::readString($root, 'name'),
            'pretty_version' => self::readString($root, 'pretty_version'),
            'version' => self::readString($root, 'version'),
            'reference' => self::readOptionalString($root, 'reference'),
            'type' => self::readString($root, 'type'),
            'install_path' => self::readString($root, 'install_path'),
            'aliases' => self::readStrings($root['aliases'] ?? null),
            'dev' => self::readBoolean($root, 'dev'),
        ], 'versions' => $validated];
    }

    /** @param array<array-key, mixed> $record */
    private static function readString(array $record, string $key): string
    {
        $value = $record[$key] ?? null;
        if (!is_string($value)) throw new \RuntimeException('Invalid installed package field: ' . $key);
        return $value;
    }

    /** @param array<array-key, mixed> $record */
    private static function readOptionalString(array $record, string $key): ?string
    {
        if (!isset($record[$key])) return null;
        return self::readString($record, $key);
    }

    /** @param array<array-key, mixed> $record */
    private static function readBoolean(array $record, string $key): bool
    {
        $value = $record[$key] ?? null;
        if (!is_bool($value)) throw new \RuntimeException('Invalid installed package flag: ' . $key);
        return $value;
    }

    /** @return list<string> */
    private static function readStrings(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) throw new \RuntimeException('Invalid installed package string list.');
        foreach ($data as $value) if (!is_string($value)) throw new \RuntimeException('Invalid installed package string.');
        return $data;
    }
}
