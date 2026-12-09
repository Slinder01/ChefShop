<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** SQL records are snake_case with DECIMAL money. Angular receives camelCase and numeric EGP amounts. */
class Records
{
    public static function present(object $row): array
    {
        $result = [];
        foreach ((array) $row as $key => $value) {
            $result[Str::camel($key)] = match ($key) {
                'base','amount','cost','sales','total','subtotal','fee','unit_cost','price' => (float) $value,
                'qty','guests','units' => (int) $value,
                'approved' => (bool) $value,
                default => $value,
            };
        }
        return $result;
    }

    public static function payment(object $row): array
    {
        return Arr::except(self::present($row), ['invoiceId','requestId']);
    }

    public static function invoices(?string $student = null): array
    {
        $invoices = DB::table('invoices')->when($student,fn ($q) => $q->where('student_id',$student))->orderBy('id')->get();
        $payments = DB::table('payments')->whereIn('invoice_id',$invoices->pluck('id'))->orderBy('date')->orderBy('id')->get()->groupBy('invoice_id');
        return $invoices->map(fn ($i) => [...self::present($i),
            'payments'=>$payments->get($i->id, collect())->map([self::class,'payment'])->values()->all()])->all();
    }

    public static function visibleOrders(Request $request): Builder
    {
        $guest = $request->session()->get('guest_order_owner');
        return DB::table('orders')->where(function ($q) use ($request, $guest) {
            $q->whereRaw('1 = 0');
            if ($request->user()) {
                $q->orWhere('user_id', $request->user()->id);
            }
            if ($guest) {
                $q->orWhere('owner_key', $guest);
            }
        });
    }

    public static function orders(Builder $query): array
    {
        $orders = $query->orderByDesc('date')->orderByDesc('id')->get();
        $lines = DB::table('order_lines')->whereIn('order_id',$orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id');
        return $orders->map(function ($o) use ($lines) {
            $items = $lines->get($o->id, collect())->map(fn ($l) =>
                [...Arr::except(self::present($l),'orderId'),'id'=>$l->product_key.'|'.$l->option])->values()->all();
            return [...Arr::except(self::present($o),['ownerKey','requestId']), 'items'=>$items,
                'contact'=>json_decode(Crypt::decryptString($o->contact), true, flags: JSON_THROW_ON_ERROR)];
        })->all();
    }

    public static function events(?string $chefUser = null): array
    {
        $allowances = DB::table('event_allowances')->when($chefUser, fn ($q) => $q->whereIn('staff_id',
            DB::table('staff')->select('id')->where('user_id',$chefUser)))->get()->groupBy('event_id');
        $events = DB::table('events')->when($chefUser,fn ($q) => $q->whereIn('id',$allowances->keys()))->orderBy('date')->get();
        return $events->map(function ($e) use ($allowances,$chefUser) {
            $row = self::present($e);
            if ($chefUser) { unset($row['sales'],$row['cost']); }
            return [...$row, 'allowances'=>$allowances->get($e->id, collect())->map(fn ($a) =>
                ['staffId'=>$a->staff_id, 'amount'=>(float) $a->amount])->values()->all()];
        })->all();
    }

    public static function state(Request $request): array
    {
        $user = $request->user();
        $finance = $user && in_array($user->role,['admin','accounting'],true);
        $data = ['version'=>1, ...array_fill_keys(['users','orders','transactions','staff','events','adjustments','invoices','productPerformance','reports'],[])];
        $data['orders'] = self::orders(self::visibleOrders($request));
        if (!$user) { return $data; }
        $data['users'] = [$user->profile()];
        if ($finance) {
            $query = User::query()->where('id','!=',$user->id);
            if ($user->role === 'accounting') { $query->whereIn('role',['student','chef']); }
            // Finance needs a roster, never other users' preferences, payment metadata or pictures.
            $data['users'] = array_merge($data['users'], $query->orderBy('name')->get(['id','username','name','email','role','active'])->toArray());
            $data['transactions'] = DB::table('transactions')->orderBy('date')->get()->map([self::class,'present'])->all();
            $data['productPerformance'] = DB::table('product_performance')->get()->map([self::class,'present'])->all();
            $data['reports'] = DB::table('payroll_reports')->orderBy('created')->get()->map(
                fn ($r) => [...self::present($r),'rows'=>json_decode($r->rows,true,flags: JSON_THROW_ON_ERROR)])->all();
        }
        if ($finance || $user->role === 'student') {
            $data['invoices'] = self::invoices($finance ? null : $user->id);
        }
        if ($finance || $user->role === 'chef') {
            $staff = DB::table('staff')->when(!$finance,fn ($q) => $q->where('user_id',$user->id))->get();
            $data['staff'] = $staff->map(fn ($s) => [...self::present($s),'userId'=>$s->user_id ?? ''])->all();
            $data['adjustments'] = DB::table('adjustments')->whereIn('staff_id',$staff->pluck('id'))->get()->map([self::class,'present'])->all();
            $data['events'] = self::events($finance ? null : $user->id);
        }
        return $data;
    }
}
