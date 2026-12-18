<?php

namespace Tests\Feature;

use App\AI\Contracts\AgentDriver;
use App\AI\Drivers\OpenRouterDriver;
use App\AI\Tools\AddToCartTool;
use App\AI\Tools\CheckOrderStatusTool;
use App\AI\Tools\GeneratePaymentLinkTool;
use App\AI\Tools\GetAlternativeProductsTool;
use App\AI\Tools\GetProductDetailsTool;
use App\AI\Tools\GetProductRecommendationsTool;
use App\AI\Tools\GetRecentOrdersTool;
use App\AI\Tools\RemoveFromCartTool;
use App\AI\Tools\SearchProductsTool;
use App\AI\Tools\ViewCartTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterDriverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.openrouter.api_key' => 'test-openrouter-key',
            'ai.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'ai.openrouter.site_url' => 'https://limitra.test',
            'ai.openrouter.app_name' => 'Limitra Test',
        ]);

        Http::preventStrayRequests();
    }

    public function test_standard_requests_use_ling_then_solar_and_translate_tools(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Here are the matching products.',
                    ],
                ]],
            ]),
        ]);

        $response = app(OpenRouterDriver::class)->complete(
            messages: [['role' => 'user', 'content' => 'Find me a phone.']],
            toolDefinitions: [[
                'name' => 'search_products',
                'description' => 'Search the product catalog.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['query' => ['type' => 'string']],
                    'required' => ['query'],
                ],
            ]],
        );

        $this->assertSame('Here are the matching products.', $response->content);
        $this->assertSame([], $response->toolCalls);
        $this->assertSame('stop', $response->finishReason);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://openrouter.test/api/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer test-openrouter-key')
                && $request->hasHeader('HTTP-Referer', 'https://limitra.test')
                && $request->hasHeader('X-Title', 'Limitra Test')
                && $request['models'] === [
                    'inclusionai/ling-3.0-flash',
                    'upstage/solar-pro4',
                ]
                && data_get($request->data(), 'tools.0.type') === 'function'
                && data_get($request->data(), 'tools.0.function.name') === 'search_products'
                && data_get($request->data(), 'tools.0.function.parameters.required') === ['query']
                && ! array_key_exists('reasoning', $request->data());
        });
    }

    public function test_openrouter_is_the_default_driver(): void
    {
        $this->assertInstanceOf(OpenRouterDriver::class, app(AgentDriver::class));
    }

    public function test_high_reasoning_requests_prioritize_deepseek_and_hide_reasoning(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call-product-search',
                            'type' => 'function',
                            'function' => [
                                'name' => 'search_products',
                                'arguments' => '{"query":"laptop"}',
                            ],
                        ]],
                    ],
                ]],
            ]),
        ]);

        $response = app(OpenRouterDriver::class)->complete(
            messages: [['role' => 'user', 'content' => 'Compare the best laptop options.']],
            toolDefinitions: [],
            highReasoning: true,
        );

        $this->assertNull($response->content);
        $this->assertSame('tool_calls', $response->finishReason);
        $this->assertSame([
            [
                'id' => 'call-product-search',
                'name' => 'search_products',
                'arguments' => ['query' => 'laptop'],
            ],
        ], $response->toolCalls);

        Http::assertSent(fn (Request $request): bool => $request['models'] === [
            'deepseek/deepseek-v4-flash-0731',
            'inclusionai/ling-3.0-flash',
            'upstage/solar-pro4',
        ] && $request['reasoning'] === [
            'effort' => 'high',
            'exclude' => true,
        ]);
    }

    public function test_anthropic_style_tool_history_is_translated_to_openai_messages(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => 'Done.'],
                ]],
            ]),
        ]);

        app(OpenRouterDriver::class)->complete(
            messages: [
                ['role' => 'user', 'content' => 'Show product 12.'],
                ['role' => 'assistant', 'content' => [[
                    'type' => 'tool_use',
                    'id' => 'call-product',
                    'name' => 'get_product_details',
                    'input' => ['product_id' => 12],
                ]]],
                ['role' => 'user', 'content' => [[
                    'type' => 'tool_result',
                    'tool_use_id' => 'call-product',
                    'content' => '{"id":12,"name":"Limitra Phone"}',
                ]]],
            ],
            toolDefinitions: [],
        );

        Http::assertSent(function (Request $request): bool {
            $messages = $request['messages'];

            return data_get($messages, '2.role') === 'assistant'
                && data_get($messages, '2.tool_calls.0.id') === 'call-product'
                && data_get($messages, '2.tool_calls.0.function.arguments') === '{"product_id":12}'
                && data_get($messages, '3.role') === 'tool'
                && data_get($messages, '3.tool_call_id') === 'call-product';
        });
    }

    public function test_empty_tool_properties_are_serialized_as_json_objects(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => 'Your cart is empty.'],
                ]],
            ]),
        ]);

        app(OpenRouterDriver::class)->complete(
            messages: [['role' => 'user', 'content' => 'Show my cart.']],
            toolDefinitions: [
                (new ViewCartTool)->getDefinition(),
                [
                    'name' => 'ping',
                    'description' => 'Health check.',
                ],
            ],
        );

        Http::assertSent(function (Request $request): bool {
            $payload = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
            $viewCartTool = $payload->tools[0] ?? null;
            $pingTool = $payload->tools[1] ?? null;

            return $viewCartTool !== null
                && $pingTool !== null
                && is_object($viewCartTool->function->parameters->properties)
                && get_object_vars($viewCartTool->function->parameters->properties) === []
                && is_array($viewCartTool->function->parameters->required)
                && $viewCartTool->function->parameters->required === []
                && is_object($pingTool->function->parameters->properties)
                && get_object_vars($pingTool->function->parameters->properties) === [];
        });
    }

    public function test_all_registered_tools_serialize_object_properties_for_openrouter(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['role' => 'assistant', 'content' => 'Hi!'],
                ]],
            ]),
        ]);

        $tools = [
            new GetProductRecommendationsTool,
            new GetProductDetailsTool,
            new GetAlternativeProductsTool,
            new CheckOrderStatusTool,
            new GetRecentOrdersTool,
            app(AddToCartTool::class),
            new ViewCartTool,
            new RemoveFromCartTool,
            new GeneratePaymentLinkTool,
            new SearchProductsTool,
        ];

        app(OpenRouterDriver::class)->complete(
            messages: [['role' => 'user', 'content' => 'Hi']],
            toolDefinitions: array_map(fn ($tool): array => $tool->getDefinition(), $tools),
        );

        Http::assertSent(function (Request $request): bool {
            $payload = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);

            if (! isset($payload->tools) || ! is_array($payload->tools) || count($payload->tools) !== 10) {
                return false;
            }

            foreach ($payload->tools as $tool) {
                if (($tool->function->parameters->type ?? null) !== 'object') {
                    return false;
                }

                if (! is_object($tool->function->parameters->properties ?? null)) {
                    return false;
                }
            }

            return true;
        });
    }
}
