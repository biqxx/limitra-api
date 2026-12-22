<?php

return [
    'cache_ttl' => (int) env('CATALOG_CACHE_TTL', 3600),
    'search_cache_ttl' => (int) env('CATALOG_SEARCH_CACHE_TTL', 120),
    'categories_cache_ttl' => (int) env('CATALOG_CATEGORIES_CACHE_TTL', 3600),
    'fuzzy_similarity_threshold' => (float) env('CATALOG_FUZZY_SIMILARITY_THRESHOLD', 0.30),
    'pricing_recalculation_chunk_size' => max(10, (int) env('PRICING_RECALCULATION_CHUNK_SIZE', 75)),
    'pricing_recalculation_delay_seconds' => max(0, (int) env('PRICING_RECALCULATION_DELAY_SECONDS', 5)),
    'max_auto_publish_supplier_usd' => (float) env('CATALOG_MAX_AUTO_PUBLISH_SUPPLIER_USD', 1500),
];
