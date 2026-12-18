<?php

namespace App\Services\Catalog;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

class ProductSearchService
{
    /** @var array<string, bool> */
    private array $trgmSupportCache = [];

    public function resetCapabilityCache(): void
    {
        $this->trgmSupportCache = [];
    }

    public function hasTrgmSupport(?ConnectionInterface $connection = null): bool
    {
        $connection ??= app('db')->connection();
        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : '';

        if ($driver !== 'pgsql') {
            return false;
        }

        $cacheKey = method_exists($connection, 'getName')
            ? (string) $connection->getName()
            : (string) spl_object_id($connection);

        if (array_key_exists($cacheKey, $this->trgmSupportCache)) {
            return $this->trgmSupportCache[$cacheKey];
        }

        try {
            $installed = $connection->selectOne("SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm'");

            return $this->trgmSupportCache[$cacheKey] = ($installed !== null);
        } catch (Throwable) {
            return $this->trgmSupportCache[$cacheKey] = false;
        }
    }

    public function applyProductSearch(
        Builder $query,
        string $rawTerm,
        bool $includeAdminFields = false,
        bool $applyRelevanceOrder = false,
    ): Builder {
        $term = $this->normalizeTerm($rawTerm);
        if ($term === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : '';

        if ($driver === 'pgsql') {
            return $this->applyPostgresProductSearch(
                $query,
                $connection,
                $term,
                $includeAdminFields,
                $applyRelevanceOrder,
            );
        }

        return $this->applyFallbackProductSearch(
            $query,
            $term,
            $includeAdminFields,
            $applyRelevanceOrder,
        );
    }

    public function applyCategorySearch(
        Builder $query,
        string $rawTerm,
        bool $applyRelevanceOrder = true,
    ): Builder {
        $term = $this->normalizeTerm($rawTerm);
        if ($term === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : '';

        if ($driver === 'pgsql') {
            $hasTrgm = $this->hasTrgmSupport($connection);
            if ($hasTrgm) {
                $this->configureTrgmThreshold($connection);
            }

            $escaped = $this->escapePgLike($term);
            $contains = '%'.$escaped.'%';
            $prefix = $escaped.'%';
            $useTrgm = $hasTrgm && mb_strlen($term) >= 3;

            $query->where(function (Builder $q) use ($contains, $term, $useTrgm): void {
                $q->whereRaw('categories.name ILIKE ?', [$contains]);
                if ($useTrgm) {
                    $q->orWhereRaw('? <% categories.name', [$term]);
                }
            });

            if ($applyRelevanceOrder) {
                $scoreSql = "(CASE WHEN LOWER(categories.name) = LOWER(?) THEN 900 WHEN categories.name ILIKE ? THEN 500 WHEN categories.name ILIKE ? THEN 300 ELSE 0 END)";
                $bindings = [$term, $prefix, $contains];

                if ($hasTrgm) {
                    $scoreSql = "({$scoreSql} + (COALESCE(word_similarity(?, categories.name), 0) * 100))";
                    $bindings[] = $term;
                }

                $query->orderByRaw("{$scoreSql} DESC", $bindings)
                    ->orderBy('categories.name', 'asc');
            }

            return $query;
        }

        $escaped = $this->escapeFallbackLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';
        $tokens = $this->tokenize($term);

        $query->where(function (Builder $q) use ($contains, $tokens): void {
            $q->whereRaw("LOWER(categories.name) LIKE LOWER(?) ESCAPE '!'", [$contains]);

            if (count($tokens) >= 2) {
                $q->orWhere(function (Builder $tokenQuery) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $tokenLike = '%'.$this->escapeFallbackLike($token).'%';
                        $tokenQuery->whereRaw("LOWER(categories.name) LIKE LOWER(?) ESCAPE '!'", [$tokenLike]);
                    }
                });
            }
        });

        if ($applyRelevanceOrder) {
            $query->orderByRaw(
                "(CASE WHEN LOWER(categories.name) = LOWER(?) THEN 900 WHEN LOWER(categories.name) LIKE LOWER(?) ESCAPE '!' THEN 500 WHEN LOWER(categories.name) LIKE LOWER(?) ESCAPE '!' THEN 300 ELSE 0 END) DESC",
                [$term, $prefix, $contains]
            )->orderBy('categories.name', 'asc');
        }

        return $query;
    }

    public function applyProductRelevanceOrder(
        Builder $query,
        string $rawTerm,
        bool $includeAdminFields = false,
    ): Builder {
        $term = $this->normalizeTerm($rawTerm);
        if ($term === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : '';

        if ($driver === 'pgsql') {
            $hasTrgm = $this->hasTrgmSupport($connection);
            $isNumericId = $includeAdminFields && ctype_digit($term);

            return $this->applyPostgresProductRelevanceOrder($query, $term, $isNumericId, $hasTrgm);
        }

        $isNumericId = $includeAdminFields && ctype_digit($term);

        return $this->applyFallbackProductRelevanceOrder($query, $term, $isNumericId);
    }

    public function applyBrandSearch(Builder $query, string $rawTerm): Builder
    {
        $term = $this->normalizeTerm($rawTerm);
        if ($term === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : '';

        if ($driver === 'pgsql') {
            $hasTrgm = $this->hasTrgmSupport($connection);
            if ($hasTrgm) {
                $this->configureTrgmThreshold($connection);
            }

            $contains = '%'.$this->escapePgLike($term).'%';
            $useTrgm = $hasTrgm && mb_strlen($term) >= 3;

            return $query->where(function (Builder $q) use ($contains, $term, $useTrgm): void {
                $q->whereRaw('products.brand ILIKE ?', [$contains]);

                if ($useTrgm) {
                    $q->orWhereRaw('? <% products.brand', [$term]);
                }
            });
        }

        $contains = '%'.$this->escapeFallbackLike($term).'%';

        return $query->whereRaw("LOWER(COALESCE(products.brand, '')) LIKE LOWER(?) ESCAPE '!'", [$contains]);
    }

    private function applyPostgresProductSearch(
        Builder $query,
        ConnectionInterface $connection,
        string $term,
        bool $includeAdminFields,
        bool $applyRelevanceOrder,
    ): Builder {
        $hasTrgm = $this->hasTrgmSupport($connection);
        if ($hasTrgm) {
            $this->configureTrgmThreshold($connection);
        }

        $escaped = $this->escapePgLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';
        $tokens = $this->tokenize($term);
        $isNumericId = $includeAdminFields && ctype_digit($term);
        $useFullTrgm = $hasTrgm && mb_strlen($term) >= 3;

        $query->where(function (Builder $searchQuery) use (
            $term,
            $contains,
            $tokens,
            $includeAdminFields,
            $isNumericId,
            $hasTrgm,
            $useFullTrgm,
        ): void {
            if ($isNumericId) {
                $searchQuery->where('products.id', (int) $term);
            }

            $method = $isNumericId ? 'orWhereRaw' : 'whereRaw';
            $searchQuery->{$method}('products.name ILIKE ?', [$contains])
                ->orWhereRaw('products.brand ILIKE ?', [$contains])
                ->orWhereRaw('products.sku ILIKE ?', [$contains]);

            if ($includeAdminFields) {
                $searchQuery->orWhereRaw('products.slug ILIKE ?', [$contains]);
            } else {
                $searchQuery->orWhereRaw('products.description ILIKE ?', [$contains]);
            }

            $searchQuery->orWhereRaw(
                "(websearch_to_tsquery('english', ?) <> ''::tsquery AND products.search_vector @@ websearch_to_tsquery('english', ?))",
                [$term, $term]
            );

            if ($useFullTrgm) {
                $searchQuery->orWhereRaw('? <% products.name', [$term])
                    ->orWhereRaw('? <% products.brand', [$term]);

                if ($includeAdminFields) {
                    $searchQuery->orWhereRaw('? <% products.sku', [$term])
                        ->orWhereRaw('? <% products.slug', [$term]);
                }
            }

            if (count($tokens) >= 2) {
                $searchQuery->orWhere(function (Builder $multiWord) use ($tokens, $includeAdminFields, $hasTrgm): void {
                    foreach ($tokens as $token) {
                        $tokenLike = '%'.$this->escapePgLike($token).'%';
                        $multiWord->where(function (Builder $tokenMatch) use ($token, $tokenLike, $includeAdminFields, $hasTrgm): void {
                            $tokenMatch->whereRaw('products.name ILIKE ?', [$tokenLike])
                                ->orWhereRaw('products.brand ILIKE ?', [$tokenLike])
                                ->orWhereRaw('products.sku ILIKE ?', [$tokenLike]);

                            if ($includeAdminFields) {
                                $tokenMatch->orWhereRaw('products.slug ILIKE ?', [$tokenLike]);
                            } else {
                                $tokenMatch->orWhereRaw('products.description ILIKE ?', [$tokenLike]);
                            }

                            if ($hasTrgm && mb_strlen($token) >= 3) {
                                $tokenMatch->orWhereRaw('? <% products.name', [$token])
                                    ->orWhereRaw('? <% products.brand', [$token]);
                            }
                        });
                    }
                });
            }
        });

        if ($applyRelevanceOrder) {
            $this->applyPostgresProductRelevanceOrder($query, $term, $isNumericId, $hasTrgm);
        }

        return $query;
    }

    private function applyPostgresProductRelevanceOrder(
        Builder $query,
        string $term,
        bool $isNumericId,
        bool $hasTrgm,
    ): Builder {
        $escaped = $this->escapePgLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';

        $cases = [];
        $bindings = [];

        if ($isNumericId) {
            $cases[] = 'WHEN products.id = ? THEN 1200';
            $bindings[] = (int) $term;
        }

        $cases[] = 'WHEN LOWER(products.sku) = LOWER(?) THEN 1000';
        $bindings[] = $term;

        $cases[] = 'WHEN LOWER(products.name) = LOWER(?) THEN 900';
        $bindings[] = $term;

        $cases[] = 'WHEN products.name ILIKE ? THEN 500';
        $bindings[] = $prefix;

        $cases[] = 'WHEN products.brand ILIKE ? THEN 450';
        $bindings[] = $prefix;

        $cases[] = 'WHEN products.name ILIKE ? THEN 300';
        $bindings[] = $contains;

        $cases[] = 'WHEN products.brand ILIKE ? THEN 250';
        $bindings[] = $contains;

        $caseSql = '(CASE '.implode(' ', $cases).' ELSE 0 END)';
        $ftSql = "(COALESCE(ts_rank_cd(products.search_vector, websearch_to_tsquery('english', ?)), 0) * 150)";
        $bindings[] = $term;

        if ($hasTrgm) {
            $trgmSql = '(GREATEST(COALESCE(word_similarity(?, products.name), 0), COALESCE(word_similarity(?, products.brand), 0)) * 100)';
            $bindings[] = $term;
            $bindings[] = $term;
            $query->orderByRaw("({$caseSql} + {$ftSql} + {$trgmSql}) DESC", $bindings);
        } else {
            $query->orderByRaw("({$caseSql} + {$ftSql}) DESC", $bindings);
        }

        return $query;
    }

    private function applyFallbackProductSearch(
        Builder $query,
        string $term,
        bool $includeAdminFields,
        bool $applyRelevanceOrder,
    ): Builder {
        $escaped = $this->escapeFallbackLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';
        $tokens = $this->tokenize($term);
        $isNumericId = $includeAdminFields && ctype_digit($term);

        $query->where(function (Builder $searchQuery) use (
            $term,
            $contains,
            $tokens,
            $includeAdminFields,
            $isNumericId,
        ): void {
            if ($isNumericId) {
                $searchQuery->where('products.id', (int) $term);
            }

            $method = $isNumericId ? 'orWhereRaw' : 'whereRaw';
            $searchQuery->{$method}("LOWER(products.name) LIKE LOWER(?) ESCAPE '!'", [$contains])
                ->orWhereRaw("LOWER(COALESCE(products.brand, '')) LIKE LOWER(?) ESCAPE '!'", [$contains])
                ->orWhereRaw("LOWER(COALESCE(products.sku, '')) LIKE LOWER(?) ESCAPE '!'", [$contains]);

            if ($includeAdminFields) {
                $searchQuery->orWhereRaw("LOWER(COALESCE(products.slug, '')) LIKE LOWER(?) ESCAPE '!'", [$contains]);
            } else {
                $searchQuery->orWhereRaw("LOWER(COALESCE(products.description, '')) LIKE LOWER(?) ESCAPE '!'", [$contains]);
            }

            if (count($tokens) >= 2) {
                $searchQuery->orWhere(function (Builder $multiWord) use ($tokens, $includeAdminFields): void {
                    foreach ($tokens as $token) {
                        $tokenLike = '%'.$this->escapeFallbackLike($token).'%';
                        $multiWord->where(function (Builder $tokenMatch) use ($tokenLike, $includeAdminFields): void {
                            $tokenMatch->whereRaw("LOWER(products.name) LIKE LOWER(?) ESCAPE '!'", [$tokenLike])
                                ->orWhereRaw("LOWER(COALESCE(products.brand, '')) LIKE LOWER(?) ESCAPE '!'", [$tokenLike])
                                ->orWhereRaw("LOWER(COALESCE(products.sku, '')) LIKE LOWER(?) ESCAPE '!'", [$tokenLike]);

                            if ($includeAdminFields) {
                                $tokenMatch->orWhereRaw("LOWER(COALESCE(products.slug, '')) LIKE LOWER(?) ESCAPE '!'", [$tokenLike]);
                            } else {
                                $tokenMatch->orWhereRaw("LOWER(COALESCE(products.description, '')) LIKE LOWER(?) ESCAPE '!'", [$tokenLike]);
                            }
                        });
                    }
                });
            }
        });

        if ($applyRelevanceOrder) {
            $this->applyFallbackProductRelevanceOrder($query, $term, $isNumericId);
        }

        return $query;
    }

    private function applyFallbackProductRelevanceOrder(
        Builder $query,
        string $term,
        bool $isNumericId,
    ): Builder {
        $escaped = $this->escapeFallbackLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';

        $cases = [];
        $bindings = [];

        if ($isNumericId) {
            $cases[] = 'WHEN products.id = ? THEN 1200';
            $bindings[] = (int) $term;
        }

        $cases[] = "WHEN LOWER(COALESCE(products.sku, '')) = LOWER(?) THEN 1000";
        $bindings[] = $term;

        $cases[] = 'WHEN LOWER(products.name) = LOWER(?) THEN 900';
        $bindings[] = $term;

        $cases[] = "WHEN LOWER(products.name) LIKE LOWER(?) ESCAPE '!' THEN 500";
        $bindings[] = $prefix;

        $cases[] = "WHEN LOWER(COALESCE(products.brand, '')) LIKE LOWER(?) ESCAPE '!' THEN 450";
        $bindings[] = $prefix;

        $cases[] = "WHEN LOWER(products.name) LIKE LOWER(?) ESCAPE '!' THEN 300";
        $bindings[] = $contains;

        $cases[] = "WHEN LOWER(COALESCE(products.brand, '')) LIKE LOWER(?) ESCAPE '!' THEN 250";
        $bindings[] = $contains;

        $query->orderByRaw('(CASE '.implode(' ', $cases).' ELSE 0 END) DESC', $bindings);

        return $query;
    }

    private function configureTrgmThreshold(ConnectionInterface $connection): void
    {
        $threshold = max(0.10, min(0.90, (float) config('catalog.fuzzy_similarity_threshold', 0.30)));

        try {
            $connection->statement(
                "SELECT set_config('pg_trgm.word_similarity_threshold', ?, false)",
                [number_format($threshold, 2, '.', '')]
            );
        } catch (Throwable) {
            // Leave Postgres's default threshold in place if session config is disallowed.
        }
    }

    private function normalizeTerm(string $rawTerm): string
    {
        return preg_replace('/\s+/u', ' ', trim($rawTerm)) ?? '';
    }

    /** @return list<string> */
    private function tokenize(string $term): array
    {
        $parts = preg_split('/\s+/u', Str::lower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_values(array_unique(array_filter(
            $parts,
            static fn (string $token): bool => mb_strlen($token) >= 2,
        )));

        if ($parts === []) {
            return [$term];
        }

        return array_slice($parts, 0, 6);
    }

    private function escapePgLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    private function escapeFallbackLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
