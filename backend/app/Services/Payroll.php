<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

class Payroll
{
    public static function calculate(object $staff, float $eventAllowance, float $manualAllowance, float $deductions): array
    {
        $gross = round($staff->base + $eventAllowance + $manualAllowance,2);
        return ['staffId'=>$staff->id,'name'=>$staff->name,'base'=>(float) $staff->base,
            'eventAllowance'=>round($eventAllowance,2),'manualAllowance'=>round($manualAllowance,2),'deductions'=>round($deductions,2),
            'gross'=>$gross,'net'=>round($gross - $deductions,2)];
    }

    public static function rows(string $month, ?string $userId = null, ?string $staffId = null): array
    {
        $staff = DB::table('staff')->when($userId,fn ($q) => $q->where('user_id',$userId))
            ->when($staffId,fn ($q) => $q->where('id',$staffId))->orderBy('name')->get();
        $ids = $staff->pluck('id');
        $start = CarbonImmutable::parse($month.'-01');
        $events = DB::table('event_allowances as a')->join('events as e','e.id','=','a.event_id')
            ->where('e.approved',true)->whereBetween('e.date',[$start->toDateString(),$start->endOfMonth()->toDateString()])
            ->whereIn('a.staff_id',$ids)->groupBy('a.staff_id')
            ->selectRaw('a.staff_id, SUM(a.amount) as total')->pluck('total','staff_id');
        $adjustments = DB::table('adjustments')->where('month',$month)->whereIn('staff_id',$ids)
            ->groupBy('staff_id','type')->selectRaw('staff_id, type, SUM(amount) as total')->get()->groupBy('staff_id');
        return $staff->map(function ($s) use ($events,$adjustments) {
            $a = $adjustments->get($s->id,collect())->pluck('total','type');
            return self::calculate($s,(float) $events->get($s->id,0),(float) $a->get('allowance',0),(float) $a->get('deduction',0));
        })->all();
    }
}
