<?php

namespace App\Services\Sourcing;

use App\Models\Product\Category;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use UnexpectedValueException;

class ProductContentEnhancer
{
    /**
     * @param  array<string, mixed>  $supplierProduct
     * @return array{supplier_product: array<string, mixed>, enhanced: array<string, mixed>}
     */
    public function enhancePayload(string $supplier, string $externalProductId, array $supplierProduct): array
    {
        if (! filled(config('ai.openrouter.api_key'))) {
            throw new UnexpectedValueException('AI product enhancement is not configured.');
        }

        $categories = $this->categories();
        $prompt = $this->prompt($supplierProduct, $categories);
        $lastError = null;
        $perModelTimeout = max(5, (int) config('ai.openrouter.product_content_timeout', 20));
        $totalBudget = max($perModelTimeout, (int) config('ai.openrouter.product_content_total_budget', 45));
        $deadline = microtime(true) + $totalBudget;

        foreach (config('ai.openrouter.product_content_models', []) as $model) {
            $remainingSeconds = (int) floor($deadline - microtime(true));
            if ($remainingSeconds < 4) {
                $lastError ??= 'AI product enhancement timed out; using deterministic fallback.';

                break;
            }
            $attemptTimeout = min($perModelTimeout, $remainingSeconds);

            try {
                $response = Http::baseUrl(rtrim((string) config('ai.openrouter.base_url'), '/'))
                    ->withToken((string) config('ai.openrouter.api_key'))
                    ->acceptJson()
                    ->withHeaders(array_filter([
                        'HTTP-Referer' => config('ai.openrouter.site_url'),
                        'X-Title' => config('ai.openrouter.app_name'),
                    ]))
                    ->connectTimeout(min((int) config('ai.openrouter.connect_timeout', 5), $attemptTimeout))
                    ->timeout($attemptTimeout)
                    ->post('chat/completions', [
                        'model' => $model,
                        'max_tokens' => max(1024, (int) config('ai.openrouter.max_tokens')),
                        'temperature' => 0.35,
                        'messages' => [
                            [
                                'role' => 'system',
                                'content' => 'You are a senior conversion copywriter and ecommerce catalog editor for a premium marketplace. Return only valid JSON, write persuasive benefit-led copy grounded in real product facts, and never invent specifications.',
                            ],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                    ]);

                if (! $response->successful()) {
                    $lastError = 'The AI provider rejected the request.';

                    continue;
                }

                $parsed = $this->parseJson(data_get($response->json(), 'choices.0.message.content'));

                return [
                    'supplier_product' => $this->supplierPreview($supplier, $externalProductId, $supplierProduct),
                    'enhanced' => $this->clean($parsed, $supplierProduct, $categories),
                ];
            } catch (ConnectionException) {
                $lastError = 'The AI provider is unavailable.';
            } catch (JsonException) {
                $lastError = 'The AI provider returned invalid product content.';
            }
        }

        throw new UnexpectedValueException($lastError ?? 'AI product enhancement is unavailable.');
    }

    /** @return array<int, array{id: int, name: string, subcategories: array<int, array{id: int, name: string}>}> */
    private function categories(): array
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->with(['subcategories' => fn ($query) => $query
                ->where('active', true)
                ->orderBy('name')
                ->select(['id', 'parent_id', 'name'])])
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'subcategories' => $category->subcategories->map(fn (Category $subcategory): array => [
                    'id' => $subcategory->id,
                    'name' => $subcategory->name,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $supplierProduct
     * @param  array<int, array<string, mixed>>  $categories
     */
    private function prompt(array $supplierProduct, array $categories): string
    {
        $structured = $supplierProduct;
        unset($structured['raw_html']);

        $sourceJson = mb_substr(json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 0, 18000);
        $categoryJson = json_encode($categories, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $disambiguationRules = ProductRecategorizationService::TAXONOMY_DISAMBIGUATION_RULES;

        return <<<PROMPT
Rewrite this supplier product for the Limitra Nigeria catalog.

Supplier product JSON:
{$sourceJson}

Available categories JSON:
{$categoryJson}

Return exactly one JSON object with this shape:
{"name":string,"brand":string,"description":string,"meta_description":string,"category_id":integer|null,"subcategory_id":integer|null,"specifications":[{"name":string,"value":string}]}

Rules:
- Use only facts supported by the supplier product. Never invent specifications, compatibility, materials, dimensions, warranties, or included items.
- Preserve the supplier's real brand when present.
- Write a high-converting, scannable product `name` (45–85 characters): front-load the real Brand + Core Product Name + 1 to 2 standout buyer-motivating specs or differentiators (e.g. size, material, battery life, waterproof rating, capacity) that immediately spark interest without keyword stuffing, all-caps, or spammy hype.
- Write a persuasive, conversion-focused `description` of 3 to 4 crisp sentences using buyer psychology:
  1. Lead immediately with a compelling, specific benefit or everyday problem solved (never repeat the product title or start with generic filler like "Experience...", "Introducing...", or "Upgrade your...").
  2. Translate the supplier's real features and specs into tangible lifestyle or performance outcomes the customer can picture using.
  3. Reinforce quality, versatility, and confidence to buy (grounded strictly in real product facts) with a natural, tasteful closing nudge to make it theirs today.
- Write a punchy, curiosity-and-benefit-driven `meta_description` of 90 to 135 characters for link previews (WhatsApp, social cards, and search snippets). Do NOT repeat the product name or brand (they already appear in the title above it). Front-load the top 2 to 3 enticing benefits/specs as a complete sentence that compels a click.
- Include at most 8 useful specifications and exclude shipping, seller, ranking, and administrative details.
- Choose category_id and subcategory_id only from the supplied category JSON. A subcategory must belong to the chosen category.
- {$disambiguationRules}
- Return JSON only, without markdown or commentary.
PROMPT;
    }

    /** @return array<string, mixed> */
    private function parseJson(mixed $content): array
    {
        if (! is_string($content) || trim($content) === '') {
            throw new JsonException('Empty AI response.');
        }

        $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
        $decoded = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new JsonException('Invalid AI response.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $supplierProduct
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<string, mixed>
     */
    private function clean(array $parsed, array $supplierProduct, array $categories): array
    {
        $categoryId = isset($parsed['category_id']) ? (int) $parsed['category_id'] : null;
        $category = collect($categories)->firstWhere('id', $categoryId);
        $subcategoryId = isset($parsed['subcategory_id']) ? (int) $parsed['subcategory_id'] : null;

        if (! $category || ! collect($category['subcategories'])->contains('id', $subcategoryId)) {
            $subcategoryId = null;
        }

        if (! $category) {
            $categoryId = null;
        }

        $specifications = collect(is_array($parsed['specifications'] ?? null) ? $parsed['specifications'] : [])
            ->map(fn (mixed $specification): array => [
                'name' => trim((string) data_get($specification, 'name')),
                'value' => trim((string) data_get($specification, 'value')),
            ])
            ->filter(fn (array $specification): bool => $specification['name'] !== '' && $specification['value'] !== '')
            ->take(8)
            ->values()
            ->all();

        $name = trim((string) ($parsed['name'] ?? '')) ?: trim((string) ($supplierProduct['title'] ?? ''));
        $brand = trim((string) ($parsed['brand'] ?? '')) ?: trim((string) ($supplierProduct['brand'] ?? ''));
        $description = trim((string) ($parsed['description'] ?? '')) ?: trim((string) ($supplierProduct['description'] ?? ''));
        $rawMetaDescription = trim((string) ($parsed['meta_description'] ?? ''));

        return [
            'name' => $name,
            'brand' => $brand,
            'description' => $description,
            'meta_description' => $this->buildMetaDescription($rawMetaDescription, $description, $name, 145),
            'category_id' => $categoryId,
            'subcategory_id' => $subcategoryId,
            'specifications' => $specifications,
        ];
    }

    /**
     * Build SEO metadata with a concise, title-free preview description.
     *
     * @param  array<string, mixed>  $enhanced
     * @return array{title: string, description: string, keywords: array<int, string>}
     */
    public function buildSeoMeta(array $enhanced, ?string $source = null): array
    {
        $name = trim((string) ($enhanced['name'] ?? ''));
        $brand = trim((string) ($enhanced['brand'] ?? ''));
        $metaDescription = isset($enhanced['meta_description']) ? (string) $enhanced['meta_description'] : null;
        $description = isset($enhanced['description']) ? (string) $enhanced['description'] : null;

        return [
            'title' => mb_substr($name.($brand !== '' ? ' — '.$brand : ''), 0, 70),
            'description' => $this->buildMetaDescription(
                $metaDescription,
                $description,
                $name !== '' ? $name : null,
                145
            ),
            'keywords' => array_values(array_filter([
                $name,
                $brand,
                $source ? trim($source) : '',
                'Limitra',
            ])),
        ];
    }

    /**
     * Resolve a concise preview description, preferring meta_description and falling back cleanly.
     */
    public function buildMetaDescription(
        ?string $metaDescription,
        ?string $description,
        ?string $productName = null,
        int $maxLength = 145,
    ): string {
        $normalizedMeta = $this->normalizePreviewText($metaDescription);
        if ($normalizedMeta !== '') {
            $cleaned = $this->stripLeadingTitle($normalizedMeta, $productName);

            return $this->truncateAtWordBoundary($cleaned, $maxLength);
        }

        $normalizedDesc = $this->normalizePreviewText($description);
        if ($normalizedDesc === '') {
            return '';
        }

        $cleaned = $this->stripLeadingTitle($normalizedDesc, $productName);

        return $this->truncateAtWordBoundary($cleaned, $maxLength);
    }

    /**
     * Truncate text at a sentence or word boundary without breaking decimals or words.
     */
    public function truncateAtWordBoundary(string $text, int $maxLength = 145): string
    {
        $clean = $this->normalizePreviewText($text);
        if ($clean === '' || mb_strlen($clean) <= $maxLength) {
            return $clean;
        }

        $minSentenceLength = (int) floor($maxLength * 0.55);
        $bestSentenceEnd = null;
        if (preg_match_all('/[.!?](?=\s|$)/u', $clean, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $charEnd = mb_strlen(substr($clean, 0, $match[1] + 1));
                if ($charEnd <= $maxLength && $charEnd >= $minSentenceLength) {
                    $bestSentenceEnd = $charEnd;
                }
            }
        }

        if ($bestSentenceEnd !== null) {
            return trim(mb_substr($clean, 0, $bestSentenceEnd));
        }

        $limit = max(1, $maxLength - 1);
        $slice = mb_substr($clean, 0, $limit);
        $nextChar = mb_substr($clean, $limit, 1);

        if ($nextChar !== '' && ! preg_match('/^[\s,.;:!?\)\]]$/u', $nextChar)) {
            $lastSpace = mb_strrpos($slice, ' ');
            if ($lastSpace !== false && $lastSpace > 0) {
                $slice = mb_substr($slice, 0, $lastSpace);
            }
        }

        $slice = preg_replace('/[\s,;:\-\x{2013}\x{2014}\/|(\x{2026}]+$/u', '', $slice) ?? $slice;
        if ($slice === '') {
            return '';
        }

        return preg_match('/[.!?]$/u', $slice) ? $slice : $slice.'…';
    }

    private function normalizePreviewText(?string $text): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags((string) $text))) ?? '';
    }

    private function stripLeadingTitle(string $text, ?string $productName): string
    {
        $title = $this->normalizePreviewText($productName);
        if (mb_strlen($title) < 4) {
            return $text;
        }

        $pattern = '/^'.preg_quote($title, '/').'(?:[:\-–—|.,]\s+|\s+(?=(?:featuring|with|delivers|offers|provides|combines|brings|includes|boasts)\b))/iu';
        if (! preg_match($pattern, $text, $match)) {
            return $text;
        }

        $remainder = ltrim(mb_substr($text, mb_strlen($match[0])));
        if (mb_strlen($remainder) < 20) {
            return $text;
        }

        return mb_strtoupper(mb_substr($remainder, 0, 1)).mb_substr($remainder, 1);
    }

    /**
     * @param  array<string, mixed>  $supplierProduct
     * @return array<string, mixed>
     */
    private function supplierPreview(string $supplier, string $externalProductId, array $supplierProduct): array
    {
        return array_merge($supplierProduct, [
            'source' => $supplier,
            'external_product_id' => $externalProductId,
        ]);
    }
}
