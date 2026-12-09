<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('The culinary institute seed contains public classroom credentials. Use a local or test environment.');
        }
        $seed = json_decode(file_get_contents(__DIR__.'/institute.json'), true, flags: JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($seed) {
            foreach ($seed['products'] as $product) {
                DB::table('products')->insertOrIgnore(Arr::except($product, 'options'));
                foreach ($product['options'] as $option) {
                    DB::table('product_options')->insertOrIgnore(['product_key'=>$product['key'], ...$option]);
                }
            }
            foreach ($seed['users'] as $row) {
                if (!User::withTrashed()->whereKey($row['id'])->exists()) {
                    User::create([...$row,'password'=>'ChefShop@2026']);
                }
            }
            foreach ($seed['transactions'] as $t) {
                DB::table('transactions')->insertOrIgnore($t);
            }
            foreach ($seed['staff'] as $s) {
                DB::table('staff')->insertOrIgnore(['user_id'=>$s['userId'], ...Arr::except($s,'userId')]);
            }
            foreach ($seed['events'] as $e) {
                DB::table('events')->insertOrIgnore(Arr::except($e,'allowances'));
                foreach ($e['allowances'] as $a) {
                    DB::table('event_allowances')->insertOrIgnore(['event_id'=>$e['id'],'staff_id'=>$a['staffId'],'amount'=>$a['amount']]);
                }
            }
            foreach ($seed['invoices'] as $i) {
                DB::table('invoices')->insertOrIgnore(['student_id'=>$i['studentId'], ...Arr::except($i,['studentId','payments'])]);
                foreach ($i['payments'] as $p) {
                    DB::table('payments')->insertOrIgnore(['invoice_id'=>$i['id'],'request_id'=>(string) Str::uuid(),
                        'receipt_id'=>$p['receiptId'], ...Arr::except($p,'receiptId')]);
                }
            }
            foreach ($seed['performance'] as $p) {
                DB::table('product_performance')->insertOrIgnore(['product_key'=>$p['productKey'],'unit_cost'=>$p['unitCost'],
                    ...Arr::except($p,['productKey','unitCost'])]);
            }
        });
    }
}
