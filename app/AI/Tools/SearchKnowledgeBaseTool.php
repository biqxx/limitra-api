<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\AI\KnowledgeDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class SearchKnowledgeBaseTool implements Tool
{
    public function getName(): string
    {
        return 'search_knowledge_base';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Search Limitra\'s indexed store policy and help documentation (shipping, delivery timelines, returns, refunds, warranty, payments, affiliates, MicroStores, FAQs). Use this before answering policy questions or complaining/return requests.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Keywords describing the customer\'s policy or help question (e.g. "return policy", "refund timeline", "delivery fee").',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Optional category filter (e.g. "shipping", "returns", "payments").',
                    ],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $rawQuery = trim((string) ($arguments['query'] ?? ''));
        $category = trim((string) ($arguments['category'] ?? ''));

        if ($rawQuery === '' && $category === '') {
            return ['documents' => [], 'message' => 'Please provide a search query.'];
        }

        $query = KnowledgeDocument::query()
            ->where('status', KnowledgeDocument::STATUS_INDEXED);

        $likeOp = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        if ($category !== '') {
            $query->where('category', $likeOp, "%{$category}%");
        }

        if ($rawQuery !== '') {
            $tokens = array_values(array_unique(array_filter(
                preg_split('/\s+/u', mb_strtolower($rawQuery), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $token): bool => mb_strlen($token) >= 2,
            )));

            $query->where(function (Builder $q) use ($rawQuery, $tokens, $likeOp): void {
                $q->where('title', $likeOp, "%{$rawQuery}%")
                    ->orWhere('category', $likeOp, "%{$rawQuery}%")
                    ->orWhere('content', $likeOp, "%{$rawQuery}%");

                foreach (array_slice($tokens, 0, 5) as $token) {
                    $q->orWhere('title', $likeOp, "%{$token}%")
                        ->orWhere('content', $likeOp, "%{$token}%");
                }
            });
        }

        $docs = $query->orderByDesc('indexed_at')
            ->latest('id')
            ->limit(5)
            ->get(['id', 'title', 'category', 'content']);

        if ($docs->isEmpty()) {
            return [
                'documents' => [],
                'message' => 'No matching policy document was found in the knowledge base.',
            ];
        }

        return [
            'documents' => $docs->map(fn (KnowledgeDocument $doc): array => [
                'id' => $doc->id,
                'title' => $doc->title,
                'category' => $doc->category,
                'snippet' => Str::limit(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $doc->content))), 900),
            ])->values()->all(),
        ];
    }
}
