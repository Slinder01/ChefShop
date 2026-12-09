<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Catalog
{
    public static function all(): array
    {
        $options = DB::table('product_options')->orderBy('id')->get()->groupBy('product_key');
        return DB::table('products')->orderBy('key')->get()->map(function ($p) use ($options) {
            return [...(array) $p, 'price'=>(float) $p->price,
                'options'=>$options->get($p->key, collect())->map(fn ($o) =>
                    ['label'=>$o->label,'price'=>(float) $o->price])->values()->all()];
        })->all();
    }
}
