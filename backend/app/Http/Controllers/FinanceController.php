<?php

namespace App\Http\Controllers;

use App\Services\Payroll;
use App\Services\Records;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceController
{
    private const MONEY = 'required|numeric|decimal:0,2|between:0.01,99999999.99';
    private const MONTH = 'required|date_format:Y-m';

    public function payroll(Request $r): array
    {
        $data = $r->validate(['month'=>self::MONTH]);
        return Payroll::rows($data['month'],$r->user()->role === 'chef' ? $r->user()->id : null);
    }

    public function report(Request $r)
    {
        $data = $r->validate(['month'=>self::MONTH]);
        $report = DB::transaction(function () use ($data) {
            $rows = Payroll::rows($data['month']);
            $record = ['id'=>'PAYROLL-'.Str::ulid(),'month'=>$data['month'],'created'=>now()->toDateTimeString(),
                'total'=>round(array_sum(array_column($rows,'net')),2)];
            DB::table('payroll_reports')->insert([...$record,'rows'=>json_encode($rows,JSON_THROW_ON_ERROR)]);
            return [...$record,'rows'=>$rows,'currency'=>'EGP','scope'=>'Institute salary report; no bank transfer'];
        });
        return response()->json($report,201);
    }

    public function staff(Request $r,?string $id = null): array
    {
        $data = $r->validate(['name'=>'required|string|max:120','base'=>'required|numeric|decimal:0,2|between:0,1000000',
            'userId'=>['nullable',Rule::exists('users','id')->where('role','chef')->where('active',true)->whereNull('deleted_at'),
                Rule::unique('staff','user_id')->ignore($id)]]);
        try {
            DB::transaction(function () use ($id,$data) {
                if ($id) {
                    $this->find('staff',$id,true);
                    // Deductions within a month may use approved allowances. Check the proposed base against each actual net.
                    $months = DB::table('adjustments')->where('staff_id',$id)->where('type','deduction')->distinct()->pluck('month');
                    foreach ($months as $month) {
                        $row = Payroll::rows($month,staffId:$id)[0];
                        abort_if(round($row['net'] - $row['base'] + $data['base'],2)<0,422,'The new base would leave a negative monthly salary.');
                    }
                }
                $this->save('staff',$id,'STAFF',['name'=>$data['name'],'base'=>$data['base'],'user_id'=>$data['userId'] ?? null]);
            },3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['userId'=>'This chef account already has a salary record.']);
        }
        return ['message'=>'Salary saved.'];
    }

    public function adjustment(Request $r): array
    {
        $data = $r->validate(['staffId'=>'required|exists:staff,id','month'=>self::MONTH,'amount'=>self::MONEY,
            'reason'=>'required|string|max:255','type'=>'required|in:allowance,deduction']);
        DB::transaction(function () use ($data) {
            $this->find('staff',$data['staffId'],true);
            if ($data['type'] === 'deduction') {
                $pay = Payroll::rows($data['month'],staffId:$data['staffId'])[0];
                abort_if($data['amount'] > $pay['net'],422,'Deductions cannot exceed the remaining salary.');
            }
            DB::table('adjustments')->insert(['id'=>'ADJ-'.Str::ulid(),'staff_id'=>$data['staffId'],
                'type'=>$data['type'],'month'=>$data['month'],'reason'=>$data['reason'],'amount'=>$data['amount']]);
        },3);
        return ['message'=>'Payroll adjustment saved.'];
    }

    public function removeAdjustment(string $id): array
    {
        DB::transaction(function () use ($id) {
            $staff = $this->find('adjustments',$id)->staff_id;
            $this->find('staff',$staff,true);
            $a = $this->find('adjustments',$id,true);
            if ($a->type === 'allowance') {
                $pay = Payroll::rows($a->month,staffId:$staff)[0];
                abort_if($a->amount > $pay['net'],422,'Removing the allowance would leave a negative salary.');
            }
            DB::table('adjustments')->where('id',$id)->delete();
        },3);
        return ['message'=>'Payroll adjustment removed.'];
    }

    public function approve(string $id): array
    {
        $this->find('events',$id);
        DB::table('events')->where('id',$id)->update(['approved'=>true]);
        return ['message'=>'Event approved.'];
    }

    public function transaction(Request $r,?string $id = null): array
    {
        $data = $r->validate(['date'=>'required|date_format:Y-m-d','department'=>'required|in:Kitchen,Catering,Store',
            'type'=>'required|in:income,expense','category'=>'required|in:sales,ingredients,stock,overhead,other',
            'amount'=>self::MONEY,'description'=>'required|string|max:255']);
        $this->save('transactions',$id,'TX',$data);
        return ['message'=>'Department transaction saved.'];
    }

    public function removeTransaction(string $id): array
    {
        abort_unless(DB::table('transactions')->where('id',$id)->delete(),404,'Transaction unavailable.');
        return ['message'=>'Department transaction removed.'];
    }

    public function performance(Request $r,?string $id = null): array
    {
        $data = $r->validate(['month'=>self::MONTH,'productKey'=>'required|exists:products,key',
            'units'=>'required|integer|between:0,10000000','unitCost'=>'required|numeric|decimal:0,2|between:0,99999999.99']);
        try {
            $this->save('product_performance',$id,'PERF',['month'=>$data['month'],'product_key'=>$data['productKey'],
                'units'=>$data['units'],'unit_cost'=>$data['unitCost']]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['productKey'=>'This product already has a record for that month.']);
        }
        return ['message'=>'Product performance saved.'];
    }

    public function invoice(Request $r): array
    {
        $data = $r->validate(['studentId'=>['required',Rule::exists('users','id')->where('role','student')->where('active',true)->whereNull('deleted_at')],
            'module'=>'required|string|max:255','amount'=>self::MONEY,'due'=>'required|date_format:Y-m-d']);
        DB::table('invoices')->insert(['id'=>'INV-'.Str::ulid(),'student_id'=>$data['studentId'],'module'=>$data['module'],
            'amount'=>$data['amount'],'due'=>$data['due'],'created'=>today()->toDateString()]);
        return ['message'=>'Module invoice created.'];
    }

    public function pay(Request $r,string $id)
    {
        $student = $r->user()->role === 'student';
        $methods = $student ? ['Demo card •••• 4242'] : ['Demo card •••• 4242','Campus cash · Demo','Bank transfer · Demo'];
        $data = $r->validate(['amount'=>self::MONEY,'method'=>['required',Rule::in($methods)],'requestId'=>'sometimes|uuid',
            'cvc'=>'prohibited','cardNumber'=>'prohibited']);
        return DB::transaction(function () use ($r,$id,$data,$student) {
            $invoice = DB::table('invoices')->where('id',$id)->when($student,fn ($q) => $q->where('student_id',$r->user()->id))->lockForUpdate()->first();
            abort_unless($invoice,404,'Invoice unavailable for this account.');
            $key = $data['requestId'] ?? (string) Str::uuid();
            $payments = DB::table('payments')->where('invoice_id',$id);
            $earlier = (clone $payments)->where('request_id',$key)->first();
            if ($earlier) { return response()->json(Records::payment($earlier)); }
            $balance = round((float) $invoice->amount - (float) $payments->sum('amount'),2);
            abort_if($data['amount'] > $balance,422,'Payment exceeds the outstanding balance.');
            $row = ['id'=>'PAY-'.Str::ulid(),'request_id'=>$key,'invoice_id'=>$id,'date'=>today()->toDateString(),
                'amount'=>$data['amount'],'method'=>$data['method'],'receipt_id'=>'MF-'.Str::ulid()];
            DB::table('payments')->insert($row);
            return response()->json(Records::payment((object) $row),201);
        },3);
    }

    private function find(string $table,string $id,bool $lock=false): object
    {
        $q = DB::table($table)->where('id',$id);
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($row,404,'The requested record was not found.');
        return $row;
    }

    private function save(string $table,?string $id,string $prefix,array $data): void
    {
        if ($id) {
            $this->find($table,$id);
            DB::table($table)->where('id',$id)->update($data);
        } else {
            DB::table($table)->insert(['id'=>$prefix.'-'.Str::ulid(),...$data]);
        }
    }
}
