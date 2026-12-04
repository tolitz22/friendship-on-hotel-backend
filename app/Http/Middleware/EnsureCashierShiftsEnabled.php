<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCashierShiftsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('financial_accounting.cashier_shifts_enabled', false), 409, 'Cashier shifts are disabled.');

        return $next($request);
    }
}
