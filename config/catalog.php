<?php

return [
    'cache_ttl' => (int) env('CATALOG_CACHE_TTL', 3600),
    'categories_cache_ttl' => (int) env('CATALOG_CATEGORIES_CACHE_TTL', 3600),
    'pricing_recalculation_chunk_size' => max(10, (int) env('PRICING_RECALCULATION_CHUNK_SIZE', 75)),
    'pricing_recalculation_delay_seconds' => max(0, (int) env('PRICING_RECALCULATION_DELAY_SECONDS', 5)),
];
