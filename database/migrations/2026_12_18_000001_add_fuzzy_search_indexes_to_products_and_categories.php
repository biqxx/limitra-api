<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $hasTrgm = $this->ensurePgTrgmExtension();

        DB::statement(<<<'SQL'
            ALTER TABLE products
            ADD COLUMN IF NOT EXISTS search_vector tsvector GENERATED ALWAYS AS (
                setweight(to_tsvector('english', coalesce(name, '')), 'A') ||
                setweight(to_tsvector('english', coalesce(brand, '')), 'A') ||
                setweight(to_tsvector('english', coalesce(sku, '')), 'A') ||
                setweight(to_tsvector('english', coalesce(slug, '')), 'B') ||
                setweight(to_tsvector('english', coalesce(description, '')), 'C')
            ) STORED
        SQL);

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS products_search_vector_gin_idx ON products USING GIN (search_vector)');

        if ($hasTrgm) {
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS products_name_trgm_idx ON products USING GIN (name gin_trgm_ops)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS products_brand_trgm_idx ON products USING GIN (brand gin_trgm_ops)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS products_sku_trgm_idx ON products USING GIN (sku gin_trgm_ops)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS products_slug_trgm_idx ON products USING GIN (slug gin_trgm_ops)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS categories_name_trgm_idx ON categories USING GIN (name gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS categories_name_trgm_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS products_slug_trgm_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS products_sku_trgm_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS products_brand_trgm_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS products_name_trgm_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS products_search_vector_gin_idx');
        DB::statement('ALTER TABLE products DROP COLUMN IF EXISTS search_vector');
    }

    private function ensurePgTrgmExtension(): bool
    {
        $installed = DB::selectOne("SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm'");
        if ($installed !== null) {
            return true;
        }

        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

            return DB::selectOne("SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm'") !== null;
        } catch (\Throwable $exception) {
            Log::warning('Unable to enable pg_trgm extension during migration; continuing with tsvector full-text search only.', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
};
