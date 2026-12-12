<?php

namespace App\Http\Controllers;

use App\Services\Records;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController
{
    public function show(Request $r,string $id): array
    {
        $order = Records::orders(Records::visibleOrders($r)->where('id',$id));
        abort_unless($order,404,'Order unavailable for this session.');
        return $order[0];
    }

    public function place(Request $r)
    {
        $mode = $r->input('fulfillment');
        $slots = $mode === 'delivery' ? ['Today · 14:00–16:00','Today · 16:00–18:00']
            : ['Today · 12:30–13:00','Today · 13:00–13:30','Today · 14:00–14:30'];
        $data = $r->validate([
            'items'=>'required|array|min:1|max:64','items.*'=>'array:productKey,option,qty,price,id',
            'items.*.productKey'=>'required|string|max:48','items.*.option'=>'required|string|max:100','items.*.qty'=>'required|integer|between:1,10',
            'contact'=>'required|array:name,email,phone,address','contact.name'=>'required|string|max:80','contact.email'=>'required|email|max:254',
            'contact.phone'=>['required','string','regex:/^[+0-9 ()-]{8,22}$/'],'contact.address'=>'nullable|required_if:fulfillment,delivery|string|max:500',
            'fulfillment'=>'required|in:pickup,delivery','slot'=>['required',Rule::in($slots)],
            'payment'=>['required',Rule::in(['Demo card •••• 4242','Pay on '.($mode === 'delivery'?'delivery':'pickup')])],
            'requestId'=>'sometimes|uuid','cvc'=>'prohibited','cardNumber'=>'prohibited',
        ]);
        $owner = $r->user() ? 'user:'.$r->user()->id : $r->session()->get('guest_order_owner');
        abort_unless($owner,419,'Reload the store to initialize your shopping session.');
        $key = $data['requestId'] ?? (string) Str::uuid();
        $previous = fn () => DB::table('orders')->where('owner_key',$owner)->where('request_id',$key)->value('id');
        if ($id = $previous()) { return response()->json($this->show($r,$id)); }
        try {
            $id = DB::transaction(function () use ($r,$data,$owner,$key) {
                $lines = [];
                $subtotalCents = 0;
                $options = DB::table('product_options')->whereIn('product_key',array_column($data['items'],'productKey'))->get()
                    ->keyBy(fn ($o) => $o->product_key.'|'.$o->label);
                foreach ($data['items'] as $item) {
                    $lineKey = $item['productKey'].'|'.$item['option'];
                    $option = $options->get($lineKey);
                    if (!$option || isset($lines[$lineKey])) {
                        throw ValidationException::withMessages(['items'=>'Select an available option once per item.']);
                    }
                    $subtotalCents += (int) round($option->price * 100) * (int) $item['qty'];
                    $lines[$lineKey] = ['product_key'=>$option->product_key,'option'=>$option->label,'price'=>$option->price,'qty'=>$item['qty']];
                }
                $fee = $data['fulfillment'] === 'delivery' ? 30 : 0;
                $id = 'CS-'.Str::ulid();
                $contact = $data['contact'];
                if ($data['fulfillment'] === 'pickup') { $contact['address'] = ''; }
                DB::table('orders')->insert(['id'=>$id,'user_id'=>$r->user()?->id,'owner_key'=>$owner,'request_id'=>$key,
                    'date'=>today()->toDateString(),'subtotal'=>$subtotalCents/100,'fee'=>$fee,'total'=>$subtotalCents/100+$fee,
                    'contact'=>Crypt::encryptString(json_encode($contact,JSON_THROW_ON_ERROR)),
                    'fulfillment'=>$data['fulfillment'],'slot'=>$data['slot'],'payment'=>$data['payment']]);
                foreach ($lines as $line) { DB::table('order_lines')->insert(['order_id'=>$id,...$line]); }
                return $id;
            },3);
        } catch (UniqueConstraintViolationException $e) {
            $id = $previous();
            if (!$id) { throw $e; }
        }
        return response()->json($this->show($r,$id),201);
    }
}
