<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreAuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $request->merge(['phone' => Customer::localPhone($request->input('phone'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['bail', 'required', 'email:rfc', 'max:255', 'unique:users,email', 'unique:customers,active_email'],
            'password' => ['required', 'string', 'max:255', Password::min(8), 'confirmed'],
            'phone' => ['bail', 'required', 'string', 'regex:/^[6-9][0-9]{9}$/', 'unique:customers,active_phone'],
            'customer_type' => ['required', Rule::in(['b2c', 'b2b'])],
            'business_name' => ['required_if:customer_type,b2b', 'nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:20'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'pincode' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
        ], Customer::DUPLICATE_MESSAGES);
        $user = DB::transaction(function () use ($data): User {
            $user = User::create(collect($data)->only(['name', 'email', 'password'])->all());
            $customer = Customer::create([
                ...collect($data)->except(['password', 'password_confirmation'])->all(),
                'customer_code' => 'WEB'.Str::upper(Str::random(20)),
                'source' => 'website', 'is_active' => true,
            ]);
            $user->customer()->associate($customer);
            $user->save();

            return $user->refresh();
        });
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return $this->profile($request, $user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $credentials = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        if (! Auth::guard('web')->attempt($credentials)) {
            return response()->json(['message' => 'Email or password is incorrect.'], 401);
        }
        $request->session()->regenerate();
        $user = Auth::guard('web')->user();
        if (! $user instanceof User || ! $user->canShop()) {
            $this->logout($request);

            return response()->json(['message' => 'This account cannot access the store. Please contact support.'], 403);
        }

        return $this->profile($request, $user);
    }

    public function currentUser(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canShop(), 403, 'This account cannot access the store.');

        return $this->profile($request, $user);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canShop(), 403, 'This account cannot access the store.');
        $customer = $user->customer;
        abort_unless($customer instanceof Customer, 404, 'Customer profile not found.');

        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $request->merge(['phone' => Customer::localPhone($request->input('phone'))]);

        $isB2b = $customer->customer_type === 'b2b';
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => [
                'bail', 'required', 'email:rfc', 'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
                Rule::unique('customers', 'active_email')->ignore($customer->id),
            ],
            'phone' => [
                'bail', 'required', 'string', 'regex:/^[6-9][0-9]{9}$/',
                Rule::unique('customers', 'active_phone')->ignore($customer->id),
            ],
            'business_name' => [$isB2b ? 'required' : 'nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:20'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'pincode' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
        ], Customer::DUPLICATE_MESSAGES);

        DB::transaction(function () use ($user, $customer, $data, $isB2b): void {
            $user->update([
                'name' => $data['name'],
                'email' => $data['email'],
            ]);

            $customer->update([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'business_name' => $isB2b ? ($data['business_name'] ?? $customer->business_name) : $customer->business_name,
                'gst_number' => $isB2b ? ($data['gst_number'] ?? null) : $customer->gst_number,
                'address_line1' => $data['address_line1'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'pincode' => $data['pincode'] ?? null,
            ]);
        });

        return $this->profile($request, $user->refresh());
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    private function profile(Request $request, User $user, int $status = 200): JsonResponse
    {
        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'customer' => CustomerResource::make($user->customer)->resolve($request),
        ], $status, ['Cache-Control' => 'no-store']);
    }
}
