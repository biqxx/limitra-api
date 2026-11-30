<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $slugMarkups = [
            // Smartphones: 130%
            'phones-smartphones' => 13000,

            // Laptops & Computers: 140%
            'computing' => 14000,

            // Electronics: 160%
            'electronics' => 16000,

            // Home Essentials: 180%
            'home' => 18000,

            // Phone Accessories: 200%
            'phones-phone-cases' => 20000,
            'phones-screen-protectors' => 20000,
            'phones-chargers-cables' => 20000,
            'phones-power-banks' => 20000,
            'phones-earbuds-headphones' => 20000,
            'phones-smartwatches' => 20000,
            'phones-memory-cards' => 20000,
            'phones-tablet-accessories' => 20000,

            // Men's Clothing & Women's Clothing: 200%
            'mens' => 20000,
            'womens' => 20000,

            // Shoes & Footwear: 200%
            'mens-shoes' => 20000,
            'mens-sneakers' => 20000,
            'mens-sandals' => 20000,
            'womens-heels' => 20000,
            'womens-sneakers' => 20000,
            'womens-sandals' => 20000,
            'kids-baby-shoes' => 20000,
            'kids-kids-shoes' => 20000,

            // Beauty & Skincare: 200%
            'beauty' => 20000,

            // Hair & Wigs: 200%
            'beauty-hair-care' => 20000,
            'beauty-wigs-extensions' => 20000,
            'beauty-hair-tools' => 20000,

            // Bags & Accessories: 220%
            'computing-laptop-bags' => 22000,
            'mens-belts' => 22000,
            'mens-sunglasses' => 22000,
            'mens-wallets' => 22000,
            'mens-caps-hats' => 22000,
            'womens-handbags' => 22000,
            'womens-sunglasses' => 22000,
            'womens-hair-accessories' => 22000,
            'kids-baby-bags' => 22000,
            'kids-school-bags' => 22000,
            'sports-sports-bags' => 22000,
            'pets-travel-accessories' => 22000,

            // Jewelry & Watches: 220%
            'mens-watches' => 22000,
            'womens-watches' => 22000,
            'womens-jewellery' => 22000,
            'kids-kids-watches' => 22000,
        ];

        $now = now();
        foreach ($slugMarkups as $slug => $basisPoints) {
            DB::table('categories')
                ->where('slug', $slug)
                ->update([
                    'profit_markup_basis_points' => $basisPoints,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // Intentionally left non-destructive so admin-edited markups are not wiped on rollback.
    }
};
