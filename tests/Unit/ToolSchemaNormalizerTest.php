<?php

namespace Tests\Unit;

use App\AI\ToolSchemaNormalizer;
use App\AI\Tools\ViewCartTool;
use PHPUnit\Framework\TestCase;

class ToolSchemaNormalizerTest extends TestCase
{
    public function test_normalizes_null_schema_to_object_with_empty_properties_object(): void
    {
        $normalized = ToolSchemaNormalizer::normalize(null);

        $this->assertSame('{"type":"object","properties":{}}', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    public function test_normalizes_view_cart_schema_without_mutating_tool_array_properties(): void
    {
        $definition = (new ViewCartTool)->getDefinition();
        $normalized = ToolSchemaNormalizer::normalize($definition['input_schema']);

        $this->assertIsArray($definition['input_schema']['properties']);
        $this->assertSame(
            '{"type":"object","properties":{},"required":[]}',
            json_encode($normalized, JSON_THROW_ON_ERROR),
        );
    }

    public function test_normalizes_nested_empty_properties_and_preserves_non_empty_schemas(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'filters' => [
                    'type' => 'object',
                    'properties' => [],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [],
                    ],
                ],
                'query' => [
                    'type' => 'string',
                    'description' => 'Search term',
                ],
            ],
            'required' => ['query'],
        ];

        $normalized = ToolSchemaNormalizer::normalize($schema);

        $this->assertSame(
            '{"type":"object","properties":{"filters":{"type":"object","properties":{}},"items":{"type":"array","items":{"type":"object","properties":{}}},"query":{"type":"string","description":"Search term"}},"required":["query"]}',
            json_encode($normalized, JSON_THROW_ON_ERROR),
        );
    }
}
