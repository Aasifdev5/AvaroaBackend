<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;

class FileManagerAccess
{
    /** Same session login as the rest of the admin panel; super admins only. */
    public function handle(Request $request, Closure $next)
    {
        if (! Session::has('LoggedIn')) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Tienes que iniciar sesión primero'], 401)
                : redirect()->back()->with('fail', 'Tienes que iniciar sesión primero');
        }

        $user = User::where('id', Session::get('LoggedIn'))->first();
        abort_unless($user && $user->is_super_admin, 403);

        View::share('user_session', $user); // layout.master and the sidebar need this

        return $next($request);
    }
}
