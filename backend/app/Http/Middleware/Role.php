<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class Role
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        abort_unless($request->user(),401,'Please sign in.');
        abort_unless(in_array($request->user()->role,$roles,true),403,'Your account cannot perform this action.');
        return $next($request);
    }
}
