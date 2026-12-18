<?php

namespace App\AI;

use stdClass;

class ToolSchemaNormalizer
{
    /**
     * Normalize a tool JSON Schema so empty object `properties` serialize as `{}` instead of `[]`.
     *
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    public static function normalize(?array $schema): array
    {
        if ($schema === null || $schema === []) {
            return [
                'type' => 'object',
                'properties' => new stdClass,
            ];
        }

        $normalized = $schema;

        if (! isset($normalized['type'])) {
            $normalized['type'] = 'object';
        }

        if ($normalized['type'] === 'object') {
            if (! array_key_exists('properties', $normalized) || $normalized['properties'] === []) {
                $normalized['properties'] = new stdClass;
            } elseif (is_array($normalized['properties'])) {
                $normalized['properties'] = array_map(
                    static fn (mixed $child): mixed => self::normalizeNode($child),
                    $normalized['properties'],
                );
            }
        }

        return $normalized;
    }

    private static function normalizeNode(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        if (array_key_exists('properties', $node)) {
            if ($node['properties'] === []) {
                $node['properties'] = new stdClass;
            } elseif (is_array($node['properties'])) {
                $node['properties'] = array_map(
                    static fn (mixed $child): mixed => self::normalizeNode($child),
                    $node['properties'],
                );
            }
        }

        if (isset($node['items']) && is_array($node['items'])) {
            $node['items'] = self::normalizeNode($node['items']);
        }

        return $node;
    }
}
