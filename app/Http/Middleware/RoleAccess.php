<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;

class RoleAccess
{
    public function handle(Request $request, Closure $next, string $area, string $mode = 'read')
    {
        abort_unless(Access::can($area, $mode === 'write'), 403, 'Role Anda tidak memiliki akses untuk tindakan ini.');

        return $next($request);
    }
}
