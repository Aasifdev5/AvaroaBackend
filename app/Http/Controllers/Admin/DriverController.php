<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

class DriverController extends Controller
{
    public function index()
    {
        if (!Session::has('LoggedIn')) {
            return redirect('Userlogin')->with('fail', 'Please login first.');
        }

        $user_session = User::findOrFail(Session::get('LoggedIn'));
        $drivers = Driver::with('user')->latest()->paginate(15);

        return view('admin.drivers.index', compact('drivers', 'user_session'));
    }

    public function create()
    {
        if (!Session::has('LoggedIn')) {
            return redirect('Userlogin')->with('fail', 'Please login first.');
        }

        $user_session = User::findOrFail(Session::get('LoggedIn'));
        $users = User::whereDoesntHave('driver')
            ->whereHas('roles', fn($q) => $q->where('name', 'driver'))
            ->get();

        return view('admin.drivers.create', compact('users', 'user_session'));
    }

    public function store(Request $request)
    {
        if (!Session::has('LoggedIn')) {
            return response()->json(['success' => false, 'message' => 'Please login first.'], 401);
        }

        $validated = $request->validate([
            'user_id'          => 'required|exists:users,id|unique:drivers,user_id',
            'license_number'   => 'required|string|max:20|unique:drivers,license_number',
            'status'           => 'required|in:available,busy,offline',
            'is_online'        => 'boolean',
            'current_lat'      => 'nullable|numeric',
            'current_long'     => 'nullable|numeric',
            'score'            => 'nullable|numeric|between:0,5',
            'acceptance_rate'  => 'nullable|numeric|between:0,100',
        ]);

        Driver::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Driver created successfully.',
            'redirect' => route('admin.drivers.index')
        ]);
    }

    public function edit(Driver $driver)
    {
        if (!Session::has('LoggedIn')) {
            return redirect('Userlogin')->with('fail', 'Please login first.');
        }

        $user_session = User::findOrFail(Session::get('LoggedIn'));
        return view('admin.drivers.edit', compact('driver', 'user_session'));
    }

    public function update(Request $request, Driver $driver)
    {
        if (!Session::has('LoggedIn')) {
            return response()->json(['success' => false, 'message' => 'Please login first.'], 401);
        }

        $validated = $request->validate([
            'license_number'   => 'required|string|max:20|unique:drivers,license_number,' . $driver->id,
            'status'           => 'required|in:available,busy,offline',
            'is_online'        => 'boolean',
            'current_lat'      => 'nullable|numeric',
            'current_long'     => 'nullable|numeric',
            'score'            => 'nullable|numeric|between:0,5',
            'penalties'        => 'nullable|integer|min:0',
            'acceptance_rate'  => 'nullable|numeric|between:0,100',
        ]);

        $driver->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Driver updated successfully.',
            'redirect' => route('admin.drivers.index')
        ]);
    }

    public function destroy(Driver $driver)
    {
        if (!Session::has('LoggedIn')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $driver->delete();
        return response()->json(['success' => true, 'message' => 'Driver deleted']);
    }

    public function bulkDelete(Request $request)
    {
        if (!Session::has('LoggedIn')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        Driver::whereIn('id', $request->ids ?? [])->delete();
        return response()->json(['success' => true, 'message' => 'Selected drivers deleted']);
    }
}
